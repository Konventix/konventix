<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AfterSettlement;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Seating\SeatUnitLedger;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\RowClaimMoved;
use Konventix\Resources\Events\SeatAssignedByOperator;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Exceptions\RowMoveQuotaRefusedException;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Models\SeatRow;
use Konventix\Resources\Support\ClosedEventSeats;
use Konventix\Resources\Support\FittingSeatRows;
use Konventix\Resources\Support\RowMoveOutcome;
use Konventix\Resources\Support\SeatRace;
use PDOException;
use Throwable;

/**
 * Moves a row ticket to another row and carries the holders' picks along by
 * position (ADR-0090 point 6, design §7.3, D-RES-10, D-RES-12): the buyer's
 * switch to another empty fitting row, or the organiser's move of the whole
 * row — also of a confirmed row ticket that holds no row at all (R1).
 *
 * An outermost transaction, retried on a deadlock (`attempts: 3`):
 *
 * 1. the target row is locked `FOR UPDATE NOWAIT` — a row a checkout, a
 *    confirmation or a plan save is taking right now is refused as busy,
 *    never waited for (a seat row is only ever locked without waiting) —
 *    then the claim;
 * 2. the target must be completely empty and whole under the lock
 *    (`FittingSeatRows::emptyMembers()`: every place live, unblocked, in the
 *    claim's categories, no occupying booking) on a published plan of the
 *    event. The **buyer** (`registrant`) moves only after the registration is
 *    confirmed (its tickets exist) and before the event starts, into a row
 *    that fits the type's size range, groups-only or not. The **organiser**
 *    (`operator`, `book-on-behalf`) moves any time, and may leave the size
 *    range down to the number of people (the tickets, or the range's minimum
 *    while none exist yet);
 * 3. every old booking is released (`row_moved`) first — the
 *    one-place-per-ticket index would refuse a holder's new seat while the old
 *    one still names the ticket;
 * 4. every target place is held in **ascending id order** inside a savepoint,
 *    all or nothing: the place at position *p* (the natural order of the
 *    refs in the row) bound to the ticket that sat at position *p* of the
 *    old row, the rest unbound. Confirmed if the old row was, else held
 *    without a clock (a pending approval or invoice keeps waiting). A single
 *    ticket that takes a place in the same instant fails one insert with
 *    `23P01` and the whole move rolls back, the release included;
 * 5. the claim names the target and holds its seat count, and Platform's
 *    `SeatUnitLedger` sets the registration's quota units to it (`changeId` =
 *    this move's id) — a refusal rolls the whole move back ("the quota has no
 *    seats left for a larger row"); the ledger locks the quotas last, as
 *    every path does.
 *
 * After the commit: `RowClaimMoved` (the metric and the mail
 * `resources.row-seat-unpicked` to each holder without a counterpart),
 * `SeatClaimPlaced`, and for an organiser's move `SeatAssignedByOperator`
 * (the audit) and `operator_changed_at`, which "Meine Registrierung" shows.
 * A refusal is recorded once the attempt has ended (`AfterSettlement`).
 *
 * A row still on its checkout clock is not moved: nobody has confirmed it.
 *
 * **A closed event is the organiser's alone** (D-RES-15, ADR-0092, #622): the
 * buyer's switch on an event that is concluded, archived or cancelled is
 * refused with `ClosedEventSeats::message()`, whatever the clock says; the
 * organiser's move passes.
 *
 * Authority is `authorize()` (R16): the claim's registrant in `registrant`
 * mode, a holder of `resources.book-on-behalf` inside the console scope in
 * `operator` mode, any system actor; the person the move is attributed to is
 * the actor.
 */
final class MoveRowClaim implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const string ACTOR_REGISTRANT = SeatRace::ACTOR_REGISTRANT;

    public const string ACTOR_OPERATOR = SeatRace::ACTOR_OPERATOR;

    public const string REASON_ROW_MOVED = 'row_moved';

    /** PostgreSQL's `lock_not_available`, what `NOWAIT` answers for a row locked elsewhere. */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
        private readonly FittingSeatRows $rows,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::AuthenticatedOrToken;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $claim = $arguments[0] ?? $arguments['claim'] ?? null;
        $target = $arguments[1] ?? $arguments['target'] ?? null;
        $actorType = $arguments[2] ?? $arguments['actorType'] ?? null;
        $actorUserId = $arguments[3] ?? $arguments['actorUserId'] ?? null;

        if (! $claim instanceof ResourceClaim || ! $target instanceof SeatRow) {
            return false;
        }

        if ($actor->type === ActorType::System) {
            return true;
        }

        // An API token acts as an organiser only (D-RES-12): it is no registrant and has no
        // user id to be attributed to. The brand is the token's own, fixed by `ResolveApiBrand`.
        if ($actor->type === ActorType::ApiToken) {
            return $actorType === self::ACTOR_OPERATOR && $actorUserId === null && $actor->can(Permission::BookOnBehalf);
        }

        if ($actorUserId !== $actor->id) {
            return false;
        }

        return match ($actorType) {
            self::ACTOR_REGISTRANT => $claim->registrant_user_id === $actor->id,
            self::ACTOR_OPERATOR => $actor->can(Permission::BookOnBehalf) && $this->mayActOnRows($actor, $claim, $target),
            default => false,
        };
    }

    /**
     * @throws ValidationException keyed `seatRowId`
     */
    public function handle(ResourceClaim $claim, SeatRow $target, string $actorType, ?string $actorUserId): RowMoveOutcome
    {
        if (! in_array($actorType, [self::ACTOR_REGISTRANT, self::ACTOR_OPERATOR], true)) {
            throw new InvalidArgumentException(sprintf('Unknown actor type [%s].', $actorType));
        }

        $moveId = (string) Str::ulid();
        $fromRowId = $claim->seat_row_id;

        try {
            return DB::transaction(fn (): RowMoveOutcome => $this->move($claim, $target, $actorType, $actorUserId, $moveId), attempts: 3);
        } catch (ValidationException $exception) {
            $this->record($claim, $actorType, RowClaimMoved::REFUSED, $fromRowId, $target->id);

            throw $exception;
        } catch (ResourceUnavailableException) {
            $this->record($claim, $actorType, RowClaimMoved::LOST_RACE, $fromRowId, $target->id);

            throw $this->refuse(__('A place of :row has just been taken; choose another row.', ['row' => $target->label]));
        } catch (RowMoveQuotaRefusedException) {
            $this->record($claim, $actorType, RowClaimMoved::QUOTA_REFUSED, $fromRowId, $target->id);

            throw $this->refuse(__('The quota has no seats left for a larger row.'));
        } catch (QueryException $exception) {
            if ((string) $exception->getCode() === self::LOCK_NOT_AVAILABLE) {
                $this->record($claim, $actorType, RowClaimMoved::BUSY, $fromRowId, $target->id);

                throw $this->refuse(__('This row is being booked right now; please try again in a moment.'));
            }

            if (self::isConcurrencyFailure($exception)) {
                $this->record($claim, $actorType, RowClaimMoved::DEADLOCK, $fromRowId, $target->id);

                throw $this->refuse(__('The row could not be moved right now; please try again.'));
            }

            throw $exception;
        } catch (PDOException $exception) {
            if (self::isConcurrencyFailure($exception)) {
                $this->record($claim, $actorType, RowClaimMoved::DEADLOCK, $fromRowId, $target->id);

                throw $this->refuse(__('The row could not be moved right now; please try again.'));
            }

            throw $exception;
        }
    }

    private function move(ResourceClaim $claim, SeatRow $target, string $actorType, ?string $actorUserId, string $moveId): RowMoveOutcome
    {
        $row = SeatRow::withoutBrandScope()
            ->whereKey($target->getKey())
            ->lock('FOR UPDATE NOWAIT')
            ->first() ?? throw $this->refuse(__('This row does not exist any more.'));

        $locked = ResourceClaim::withoutBrandScope()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();
        $window = $this->guard($locked, $row, $actorType);

        $old = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $locked->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($old as $booking) {
            if ($booking->state === BookingState::Held && $booking->hold_expires_at !== null) {
                throw $this->refuse(__('This row ticket is still being checked out; it can be moved once it is confirmed.'));
            }
        }

        $members = $this->rows->emptyMembers($row, $locked->resource_type_ids, $window)
            ?? throw $this->refuse(__(':row is not completely empty, or not every place of it is open to this ticket.', ['row' => $row->label]));

        $confirmed = $old->isEmpty()
            ? $locked->confirmed_at !== null
            : $old->every(fn (ResourceBooking $booking): bool => $booking->state === BookingState::Confirmed);

        // Who sat where, by position in the old row — read before the release.
        $byPosition = $this->ticketsByPosition($old);
        $previousRefs = $actorType === self::ACTOR_OPERATOR ? $this->refsOf(array_values(array_map(strval(...), $old->pluck('resource_id')->all()))) : [];

        foreach ($old as $booking) {
            $this->release->handle($booking, BookingState::Released, self::REASON_ROW_MOVED);
        }

        $positions = $this->positionsOf($members);
        $seated = [];

        $bookings = DB::transaction(function () use ($members, $positions, $byPosition, $locked, $window, $confirmed, &$seated): array {
            $taken = [];

            foreach ($members as $place) {
                $admissionId = $byPosition[$positions[$place->id]] ?? null;

                $booking = $this->hold->handle(
                    resource: $place,
                    holderType: ResourceBooking::HOLDER_REGISTRATION,
                    holderId: $locked->registration_id,
                    startsAt: $window->starts_at,
                    endsAt: $window->ends_at,
                    quantity: 1,
                    registrationId: $locked->registration_id,
                    claimId: $locked->id,
                    admissionId: $admissionId,
                    holdMinutes: 0,
                );

                if ($admissionId !== null) {
                    $seated[] = $admissionId;
                }

                $taken[] = $confirmed ? $this->confirm->handle($booking) : $booking;
            }

            return $taken;
        });

        $resizes = $locked->seat_row_id === null || $locked->quantity !== $row->seat_count;
        $fromRowId = $locked->seat_row_id;

        $locked->forceFill([
            'seat_row_id' => $row->id,
            'quantity' => $row->seat_count,
            'state' => ClaimState::Placed,
            'operator_changed_at' => $actorType === self::ACTOR_OPERATOR ? now() : null,
        ])->save();

        if ($resizes) {
            $adjustment = app(SeatUnitLedger::class)->adjust($locked->brand_id, $locked->registration_id, $row->seat_count, $moveId);

            if (! $adjustment->ok) {
                throw new RowMoveQuotaRefusedException(sprintf('The quota refused %d seats for claim [%s]: %s.', $row->seat_count, $locked->id, (string) $adjustment->refusal));
            }
        }

        $unpicked = array_values(array_diff(array_values($byPosition), $seated));
        $claim->setRawAttributes($locked->getAttributes(), true);

        AfterCommit::dispatch(new SeatClaimPlaced(
            claimId: $locked->id,
            registrationId: $locked->registration_id,
            eventId: $locked->event_id,
            brandId: $locked->brand_id,
            placeIds: array_map(static fn (ResourceBooking $booking): string => $booking->resource_id, $bookings),
        ));
        AfterCommit::dispatch(new RowClaimMoved(
            brandId: $locked->brand_id,
            eventId: $locked->event_id,
            registrationId: $locked->registration_id,
            claimId: $locked->id,
            actorType: $actorType,
            outcome: RowClaimMoved::MOVED,
            fromSeatRowId: $fromRowId,
            toSeatRowId: $row->id,
            unpickedAdmissionIds: $unpicked,
        ));

        if ($actorType === self::ACTOR_OPERATOR) {
            AfterCommit::dispatch(new SeatAssignedByOperator(
                brandId: $locked->brand_id,
                eventId: $locked->event_id,
                registrationId: $locked->registration_id,
                claimId: $locked->id,
                refs: $this->refsOf(array_values(array_map(strval(...), $members->modelKeys()))),
                actorUserId: $actorUserId,
                previousRefs: $previousRefs,
            ));
        }

        return new RowMoveOutcome(
            claimId: $locked->id,
            seatRowId: $row->id,
            seatRowLabel: $row->label,
            seatCount: $row->seat_count,
            unpickedAdmissionIds: $unpicked,
        );
    }

    /**
     * The rules of design §7.3 step 2 that do not need the bookings; answers
     * the event window the target's bookings are made for.
     */
    private function guard(ResourceClaim $claim, SeatRow $row, string $actorType): ResourceEventWindow
    {
        if (! $claim->isRowClaim() || $claim->state === ClaimState::Released) {
            throw $this->refuse(__('This registration holds no row ticket any more.'));
        }

        // A closed event's row is the organiser's alone (D-RES-15, ADR-0092):
        // the buyer's switch is refused, the organiser's move passes.
        if ($actorType === self::ACTOR_REGISTRANT) {
            ClosedEventSeats::refuse($claim->brand_id, $claim->event_id, 'seatRowId');
        }

        if ($row->brand_id !== $claim->brand_id || $row->event_id !== $claim->event_id) {
            throw $this->refuse(__('This row belongs to another event.'));
        }

        if ($row->id === $claim->seat_row_id && $claim->state === ClaimState::Placed) {
            throw $this->refuse(__('The row ticket already holds :row.', ['row' => $row->label]));
        }

        $published = Plan::withoutBrandScope()
            ->whereKey($row->plan_id)
            ->where('event_id', $claim->event_id)
            ->whereNotNull('published_at')
            ->exists();

        if (! $published) {
            throw $this->refuse(__('The plan of :row is not published.', ['row' => $row->label]));
        }

        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id)
            ?? throw $this->refuse(__('The event window is not projected yet; please try again later.'));

        $people = ResourceAdmission::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('registration_id', $claim->registration_id)
            ->where('state', '!=', ResourceAdmission::STATE_REVOKED)
            ->count();

        if ($actorType === self::ACTOR_REGISTRANT) {
            if ($people === 0) {
                throw $this->refuse(__('You can change the row once your registration is confirmed.'));
            }

            if (! now()->lt($window->starts_at)) {
                throw $this->refuse(__('The event has started; the row can no longer be changed here. Please ask the organiser.'));
            }

            if ($row->seat_count < (int) $claim->row_seats_min || $row->seat_count > (int) $claim->row_seats_max) {
                throw $this->refuse(__(':row does not fit this ticket: it has :count seats.', ['row' => $row->label, 'count' => $row->seat_count]));
            }

            return $window;
        }

        $floor = $people > 0 ? max(2, $people) : max(2, (int) $claim->row_seats_min);

        if ($row->seat_count < $floor) {
            throw $this->refuse(__(':row has fewer seats than this ticket has people (:count).', ['row' => $row->label, 'count' => $floor]));
        }

        return $window;
    }

    /**
     * The tickets of the old row by their position in it, 1-based: the
     * natural order of the refs (`resources.seat_row_position`, then ref and
     * id, so a gap or a missing position still yields a strict order).
     *
     * @param  Collection<int, ResourceBooking>  $old
     * @return array<int, string> position => admission id
     */
    private function ticketsByPosition(Collection $old): array
    {
        if ($old->isEmpty()) {
            return [];
        }

        $places = BookableResource::withoutBrandScope()->withTrashed()->whereIn('id', $old->pluck('resource_id')->all())->get();
        $positions = $this->positionsOf($places);
        $byPosition = [];

        foreach ($old as $booking) {
            if ($booking->admission_id !== null && isset($positions[$booking->resource_id])) {
                $byPosition[$positions[$booking->resource_id]] = $booking->admission_id;
            }
        }

        ksort($byPosition);

        return $byPosition;
    }

    /**
     * @param  BaseCollection<int, BookableResource>  $places
     * @return array<string, int> place id => 1-based position
     */
    private function positionsOf(BaseCollection $places): array
    {
        $ordered = $places->sort(static function (BookableResource $a, BookableResource $b): int {
            return [$a->seat_row_position ?? PHP_INT_MAX, (string) $a->ref, $a->id] <=> [$b->seat_row_position ?? PHP_INT_MAX, (string) $b->ref, $b->id];
        })->values();

        $positions = [];

        foreach ($ordered as $index => $place) {
            $positions[$place->id] = $index + 1;
        }

        return $positions;
    }

    /**
     * @param  list<string>  $placeIds
     * @return list<string>
     */
    private function refsOf(array $placeIds): array
    {
        $refs = array_values(BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $placeIds)
            ->get(['id', 'ref', 'label'])
            ->map(static fn (BookableResource $place): string => (string) ($place->ref ?? $place->label))
            ->all());

        sort($refs, SORT_NATURAL);

        return $refs;
    }

    private function record(ResourceClaim $claim, string $actorType, string $outcome, ?string $fromRowId, string $toRowId): void
    {
        AfterSettlement::dispatch(new RowClaimMoved(
            brandId: $claim->brand_id,
            eventId: $claim->event_id,
            registrationId: $claim->registration_id,
            claimId: $claim->id,
            actorType: $actorType,
            outcome: $outcome,
            fromSeatRowId: $fromRowId,
            toSeatRowId: $toRowId,
        ));
    }

    private static function isConcurrencyFailure(Throwable $exception): bool
    {
        $code = (string) $exception->getCode();

        return $code === '40P01' || $code === '40001'
            || str_contains($exception->getMessage(), 'deadlock detected')
            || str_contains($exception->getMessage(), 'could not serialize access');
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['seatRowId' => $message]);
    }
}
