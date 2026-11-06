<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\DryRun\DryRunContext;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Data\OperatorPlacementData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\SeatAssignedByOperator;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\ClaimAdmissions;
use Konventix\Resources\Support\EligiblePlaces;
use Konventix\Resources\Support\PlaceRef;
use Konventix\Resources\Support\SeatRace;

/**
 * The orga seats a registration (#279). Two shapes, decided by the rows:
 *
 * - ticket-level (every row names an admission): `AssignPlaceToAdmission`
 *   per row inside one outer transaction, so a refused later row rolls the
 *   earlier ones back;
 * - registration-level (no row names one): `AssignPlacesToRegistration`
 *   with the full submitted set. That Action replaces ALL of the claim's
 *   bookings, so a caller changing one seat of a group submits the seats
 *   it keeps too; a place the claim already holds is released and
 *   re-taken inside the same transaction.
 *
 * - mixed (some rows name an admission, "+1" extra seats do not): the
 *   ticket rows as above, then the unbound rows by hand. `AssignPlacesToRegistration`
 *   would release the just-bound bookings, so the unbound bookings the
 *   claim holds and the submission drops are released, and unbound places
 *   it does not hold yet are held and confirmed.
 *
 * Two things ride along with either shape (#488):
 *
 * - a swap: in the ticket path, every ticket whose submitted place differs
 *   from its current one gives that seat up first, so two tickets can trade
 *   seats in one save (the surrounding transaction restores them if a row
 *   fails);
 * - a clear: `releaseAdmissionIds` frees those tickets' seats of this claim
 *   (needs `resources.release-bookings`), the claim settling to `placed` or
 *   `unplaced` as `ReleaseSeatForOperator` does.
 *
 * A row ticket's claim (ADR-0090, design §7.2/§7.4) is seated inside its row
 * only, and nothing the dialog submits frees a place of it: the ticket rows
 * name places of the row; every ticket that moves is re-held unbound first
 * (`UnbindRowSeat`) and then takes its new place through the pick's rebind,
 * so two holders can trade seats in one save; a cleared ticket is unbound,
 * not released; and the row's unpicked places are never dropped — a row is
 * moved as a whole (`MoveRowClaim`), never thinned.
 *
 * Nothing is mailed; the audit event is dispatched after the outermost commit.
 */
final class PlaceClaimForOperator implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const string REASON_REPLACED = 'operator_replaced';

    public const string REASON_MOVED = AssignPlaceToAdmission::REASON_REPICKED;

    public function __construct(
        private readonly AssignPlaceToAdmission $assignToAdmission,
        private readonly AssignPlacesToRegistration $assignToRegistration,
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
        private readonly EligiblePlaces $eligiblePlaces,
        private readonly UnbindRowSeat $unbind,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    /**
     * The claim must lie in the console scope; a placement that frees tickets
     * (`releaseAdmissionIds`) additionally needs `release-bookings` (R15, the
     * row-dependent half of the old inline check).
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        // The person the change is attributed to is the actor (as for the seat picks, R16);
        // a UI flag asks `can()` on the row alone, with no attribution to compare.
        $attributedTo = $arguments[2] ?? $arguments['actorUserId'] ?? null;

        if ($actor->type === ActorType::User && $attributedTo !== null && $attributedTo !== $actor->id) {
            return false;
        }

        if (! $this->mayActOnRows($actor, ...$arguments)) {
            return false;
        }

        $data = $arguments[1] ?? $arguments['data'] ?? null;

        if ($data instanceof OperatorPlacementData && $data->releaseAdmissionIds !== []) {
            return $actor->can(Permission::ReleaseBookings);
        }

        return true;
    }

    /**
     * @throws ValidationException keyed `placeIds`
     */
    public function handle(ResourceClaim $claim, OperatorPlacementData $data, ?string $actorUserId): void
    {
        $rows = $data->assignments;
        $releaseIds = array_values(array_unique($data->releaseAdmissionIds));

        if (($rows === [] && $releaseIds === []) || count($rows) > $claim->quantity) {
            throw $this->refuse(__('This registration has :count seats; the placement names :rows.', ['count' => $claim->quantity, 'rows' => count($rows)]));
        }

        $admissionIds = array_map(static fn (array $row): ?string => $row['admissionId'] ?? null, $rows);
        $bound = array_filter($admissionIds, static fn (?string $id): bool => $id !== null);

        if (count(array_unique($bound)) !== count($bound) || array_intersect($bound, $releaseIds) !== []) {
            throw $this->refuse(__('A ticket can have only one seat.'));
        }

        if ($rows !== []) {
            $firstId = (string) $rows[0]['placeId'];
            $first = BookableResource::withoutBrandScope()->withTrashed()->find($firstId);
            $ref = $first === null ? $firstId : (string) ($first->ref ?? $first->label);
        } else {
            $ref = null;
        }

        // Set by a race-shaped catch in the unbound path, read once the
        // transaction has unwound: the metrics listener's own query would
        // fail inside an aborted transaction (as in `AssignPlacesToRegistration`).
        $raceRefusalReason = null;

        try {
            DB::transaction(function () use ($claim, $rows, $bound, $releaseIds, $actorUserId, &$previousRefs, &$raceRefusalReason): void {
                // Claim first: the order the pick Actions lock in.
                $claim = ResourceClaim::withoutBrandScope()->whereKey($claim->getKey())->lockForUpdate()->firstOrFail();
                $previousRefs = $this->refsHeld($claim);

                if ($claim->isRowClaim()) {
                    if (! $this->placeInRow($claim, $rows, $releaseIds, $actorUserId)) {
                        return;
                    }
                } elseif ($this->changesNothing($claim, $rows, $releaseIds)) {
                    return;
                } else {
                    $this->placeSingles($claim, $rows, $bound, $releaseIds, $actorUserId, $raceRefusalReason);
                }

                $claim->refresh();

                if ($releaseIds !== [] && ! $claim->isRowClaim()) {
                    $this->settleState($claim);
                }

                $claim->forceFill(['operator_changed_at' => now()])->save();

                $event = new SeatAssignedByOperator(
                    brandId: $claim->brand_id,
                    eventId: $claim->event_id,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    refs: $this->refsHeld($claim),
                    actorUserId: $actorUserId,
                    previousRefs: $previousRefs,
                );
                AfterCommit::dispatch($event);
            });
        } catch (ValidationException $exception) {
            if ($raceRefusalReason !== null) {
                // A dry run that is refused is not a refused booking: the counter stays put.
                app(DryRunContext::class)->unlessDryRun(static fn () => event(new ResourceBookingRefused(
                    brandId: $claim->brand_id,
                    eventId: $claim->event_id,
                    registrationId: $claim->registration_id,
                    reason: $raceRefusalReason,
                )));
            }

            throw $exception;
        } catch (DeadlockException) {
            throw $this->changing($ref);
        } catch (QueryException $exception) {
            if (SeatRace::isRaceFailure($exception)) {
                throw $this->changing($ref);
            }

            throw $exception;
        }
    }

    /**
     * The single-ticket placement (#279, #488): ticket rows, unbound rows, or
     * the registration-level pick.
     *
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     * @param  array<int, string>  $bound
     * @param  list<string>  $releaseIds
     */
    private function placeSingles(ResourceClaim $claim, array $rows, array $bound, array $releaseIds, ?string $actorUserId, ?string &$raceRefusalReason): void
    {
        $this->releaseCleared($claim, $releaseIds);

        if ($bound !== []) {
            $ticketRows = array_values(array_filter($rows, static fn (array $row): bool => ($row['admissionId'] ?? null) !== null));

            $this->releaseDroppedUnbound($claim, $rows);
            $this->releaseMoving($claim, $ticketRows);
            $this->placeTickets($claim, $ticketRows, $actorUserId);
            $this->placeUnbound($claim, array_values(array_filter($rows, static fn (array $row): bool => ($row['admissionId'] ?? null) === null)), $raceRefusalReason);
        } elseif ($rows !== []) {
            // The pick path replaces ALL of the claim's bookings, so a
            // ticket's seat missing from the submission would be freed
            // without the release check; only a clear (above) may do that.
            $keptTicketSeat = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->whereNotNull('admission_id')
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($keptTicketSeat) {
                throw $this->refuse(__('A ticket keeps its seat unless it is cleared; submit the ticket with its seat or clear it.'));
            }

            $this->assignToRegistration->handle(
                $claim,
                array_map(static fn (array $row): string => $row['placeId'], $rows),
                AssignPlacesToRegistration::ACTOR_OPERATOR,
                $actorUserId,
            );
        }
    }

    /**
     * A row ticket's placement (design §7.2, §7.4): only places of the
     * claim's row, the moving tickets unbound first, a cleared ticket
     * unbound, the unpicked places left alone. Answers whether anything
     * changed.
     *
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     * @param  list<string>  $releaseIds
     */
    private function placeInRow(ResourceClaim $claim, array $rows, array $releaseIds, ?string $actorUserId): bool
    {
        if ($claim->seat_row_id === null || $claim->state !== ClaimState::Placed) {
            throw $this->refuse(__('This row ticket has no row at the moment.'));
        }

        $rowPlaceIds = BookableResource::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->where('seat_row_id', $claim->seat_row_id)
            ->pluck('id')
            ->all();

        foreach ($rows as $row) {
            if (! in_array($row['placeId'], $rowPlaceIds, true)) {
                throw $this->refuse(__('A row ticket\'s seat moves only inside its row; :ref is not in it.', ['ref' => PlaceRef::of($row['placeId'], $claim->brand_id)]));
            }
        }

        $live = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $seatOf = $live->whereNotNull('admission_id')->pluck('resource_id', 'admission_id');

        $ticketRows = array_values(array_filter($rows, static fn (array $row): bool => ($row['admissionId'] ?? null) !== null));
        $moving = array_values(array_filter($ticketRows, static fn (array $row): bool => $seatOf->get((string) $row['admissionId']) !== $row['placeId']));
        $cleared = array_values(array_filter($releaseIds, static fn (string $id): bool => $seatOf->has($id)));

        if ($moving === [] && $cleared === []) {
            return false;
        }

        $seatable = ClaimAdmissions::for($claim)->pluck('id')->all();

        foreach ($moving as $row) {
            if (! in_array($row['admissionId'], $seatable, true)) {
                throw $this->refuse(__('This ticket cannot be seated on this registration.'));
            }
        }

        // Everybody who moves or is cleared gives the seat back to the row
        // first, so the new places below are unbound when they are taken —
        // which is what lets two holders trade seats in one save.
        foreach ($live as $booking) {
            $admissionId = $booking->admission_id;

            if ($admissionId === null) {
                continue;
            }

            $movingThis = array_filter($moving, static fn (array $row): bool => $row['admissionId'] === $admissionId) !== [];

            if ($movingThis || in_array($admissionId, $cleared, true)) {
                $this->unbind->handle($booking, $movingThis ? self::REASON_MOVED : ReleaseSeatForOperator::REASON);
            }
        }

        foreach ($moving as $row) {
            $admission = ResourceAdmission::withoutBrandScope()
                ->where('brand_id', $claim->brand_id)
                ->whereKey($row['admissionId'])
                ->firstOrFail();

            $this->assignToAdmission->handle($claim, $admission, $row['placeId'], AssignPlaceToAdmission::ACTOR_OPERATOR, $actorUserId);
        }

        return true;
    }

    /**
     * A submission that releases nothing, names only places the claim already
     * holds (a ticket row on its own ticket's place) and leaves no other
     * booking of the claim behind is a save of what is already there: it
     * neither stamps the claim nor announces a change.
     *
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     * @param  list<string>  $releaseIds
     */
    private function changesNothing(ResourceClaim $claim, array $rows, array $releaseIds): bool
    {
        if ($releaseIds !== [] || $rows === []) {
            return false;
        }

        $live = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('admission_id', 'resource_id');

        if ($live->count() !== count($rows)) {
            return false;
        }

        foreach ($rows as $row) {
            if (! $live->has($row['placeId'])) {
                return false;
            }

            if (($row['admissionId'] ?? null) !== null && $live->get($row['placeId']) !== $row['admissionId']) {
                return false;
            }
        }

        return true;
    }

    /**
     * The cleared tickets' seats of this claim, freed the way "Freigeben" on
     * the card frees one.
     *
     * @param  list<string>  $admissionIds
     */
    private function releaseCleared(ResourceClaim $claim, array $admissionIds): void
    {
        if ($admissionIds === []) {
            return;
        }

        $bookings = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('admission_id', $admissionIds)
            ->whereIn('state', BookingState::occupyingValues())
            ->lockForUpdate()
            ->get();

        foreach ($bookings as $booking) {
            $this->release->handle($booking, BookingState::Released, ReleaseSeatForOperator::REASON);
        }
    }

    /**
     * Every ticket submitted on a different place than it holds gives its
     * current seat up first, so tickets can trade seats: the new holds below
     * then find the places free. A ticket submitted on the place it already
     * holds is left alone.
     *
     * @param  list<array{admissionId: ?string, placeId: string}>  $ticketRows
     */
    private function releaseMoving(ResourceClaim $claim, array $ticketRows): void
    {
        foreach ($ticketRows as $row) {
            $moving = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->where('admission_id', $row['admissionId'])
                ->where('resource_id', '!=', $row['placeId'])
                ->whereIn('state', BookingState::occupyingValues())
                ->lockForUpdate()
                ->get();

            foreach ($moving as $booking) {
                $this->release->handle($booking, BookingState::Released, self::REASON_MOVED);
            }
        }
    }

    private function settleState(ResourceClaim $claim): void
    {
        $remaining = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->exists();

        $claim->forceFill(['state' => $remaining ? ClaimState::Placed : ClaimState::Unplaced])->save();
    }

    /**
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     */
    private function placeTickets(ResourceClaim $claim, array $rows, ?string $actorUserId): void
    {
        $seatable = ClaimAdmissions::for($claim)->pluck('id')->all();

        foreach ($rows as $row) {
            $admission = ResourceAdmission::withoutBrandScope()
                ->whereKey($row['admissionId'])
                ->where('registration_id', $claim->registration_id)
                ->first();

            if ($admission === null || $admission->isRevoked()) {
                throw $this->refuse(__('This ticket cannot be seated on this registration.'));
            }

            if (! in_array($admission->getKey(), $seatable, true)) {
                throw $this->refuse(__('This ticket already has a seat through another booking of this registration.'));
            }

            $siblingHolds = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->where('resource_id', $row['placeId'])
                ->whereNotNull('admission_id')
                ->where('admission_id', '!=', $admission->id)
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($siblingHolds) {
                throw $this->refuse(__('Place :ref is held by another ticket of this booking — change or clear that ticket too.', ['ref' => PlaceRef::of($row['placeId'], $claim->brand_id)]));
            }

            $holdsIt = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->where('admission_id', $admission->id)
                ->where('resource_id', $row['placeId'])
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($holdsIt) {
                continue;
            }

            $this->assignToAdmission->handle($claim, $admission, $row['placeId'], AssignPlaceToAdmission::ACTOR_OPERATOR, $actorUserId);
        }
    }

    /**
     * Unbound occupying bookings of the claim on a place no row submits
     * (a place submitted on a ticket row is rebound by the ticket Action).
     *
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     */
    private function releaseDroppedUnbound(ResourceClaim $claim, array $rows): void
    {
        $submitted = array_map(static fn (array $row): string => $row['placeId'], $rows);

        $dropped = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereNull('admission_id')
            ->whereIn('state', BookingState::occupyingValues())
            ->whereNotIn('resource_id', $submitted)
            ->lockForUpdate()
            ->get();

        foreach ($dropped as $booking) {
            $this->release->handle($booking, BookingState::Released, self::REASON_REPLACED);
        }
    }

    /**
     * @param  list<array{admissionId: ?string, placeId: string}>  $rows
     */
    private function placeUnbound(ResourceClaim $claim, array $rows, ?string &$raceRefusalReason): void
    {
        if ($rows === []) {
            return;
        }

        $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id)
            ?? throw $this->refuse(__('The event window is not projected yet; please try again later.'));

        $newlyHeld = [];

        foreach ($rows as $row) {
            $placeId = $row['placeId'];

            $held = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->where('resource_id', $placeId)
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($held) {
                continue;
            }

            $place = $this->eligiblePlaces->forClaim($claim, [$placeId])->first();
            $ref = $place === null ? PlaceRef::of($placeId, $claim->brand_id) : (string) ($place->ref ?? $place->label);

            if ($place === null) {
                throw $this->refuse(__('Place :ref is not available for this registration.', ['ref' => $ref]));
            }

            $occupied = ResourceBooking::withoutBrandScope()
                ->where('resource_id', $placeId)
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($occupied) {
                throw $this->refuse(__('Place :ref is already taken.', ['ref' => $ref]));
            }

            $total = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $claim->id)
                ->whereIn('state', BookingState::occupyingValues())
                ->count();

            if ($total >= $claim->quantity) {
                throw $this->refuse(__('This registration has :count seats; the placement names :rows.', ['count' => $claim->quantity, 'rows' => $total + 1]));
            }

            try {
                $this->confirm->handle($this->hold->handle(
                    resource: $place,
                    holderType: ResourceBooking::HOLDER_REGISTRATION,
                    holderId: $claim->registration_id,
                    startsAt: $window->starts_at,
                    endsAt: $window->ends_at,
                    quantity: 1,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    admissionId: null,
                ));
            } catch (ResourceUnavailableException) {
                $raceRefusalReason = 'unavailable';

                throw $this->taken($ref);
            } catch (DeadlockException) {
                $raceRefusalReason = 'deadlock';

                throw $this->taken($ref);
            } catch (QueryException $exception) {
                if (SeatRace::isRaceFailure($exception)) {
                    $raceRefusalReason = (string) $exception->getCode() === '40P01' ? 'deadlock' : 'unavailable';

                    throw $this->taken($ref);
                }

                throw $exception;
            }

            $newlyHeld[] = $placeId;
        }

        $claim->forceFill(['state' => ClaimState::Placed])->save();

        if ($newlyHeld === []) {
            return;
        }

        $event = new SeatClaimPlaced(
            claimId: $claim->id,
            registrationId: $claim->registration_id,
            eventId: $claim->event_id,
            brandId: $claim->brand_id,
            placeIds: $newlyHeld,
        );
        // The outermost commit, the ambient brand and actor restored around
        // it (R13).
        AfterCommit::dispatch($event);
    }

    private function changing(?string $ref): ValidationException
    {
        if ($ref === null) {
            return $this->refuse(__('The seats are being changed right now; please try again.'));
        }

        return $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
    }

    private function taken(string $ref): ValidationException
    {
        return $this->refuse(__('Place :ref has just been taken by someone else.', ['ref' => $ref]));
    }

    /**
     * @return list<string>
     */
    private function refsHeld(ResourceClaim $claim): array
    {
        $resourceIds = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->pluck('resource_id');

        $refs = [];

        foreach (BookableResource::withoutBrandScope()->withTrashed()->whereIn('id', $resourceIds)->get() as $place) {
            $refs[] = (string) ($place->ref ?? $place->label);
        }

        sort($refs);

        return $refs;
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['placeIds' => $message]);
    }
}
