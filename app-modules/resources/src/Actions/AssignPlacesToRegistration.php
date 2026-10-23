<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource;
// Aliased: an unqualified "Resource" in a docblock generic collides with
// PHP's `resource` pseudo-type and pint's docblock fixer silently lowercases
// it (the same trap fixed in tests/Helpers.php).
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\ClosedEventSeats;
use Konventix\Resources\Support\EligiblePlaces;
use Konventix\Resources\Support\PlaceRef;
use Konventix\Resources\Support\SeatRace;

/**
 * Places a seat claim on concrete places (seating design §7.3) — the one
 * pick path, used by the picker's controller, the console reseat and
 * `resources:assign-place`.
 *
 * One transaction: the claim row is locked `FOR UPDATE` so two picks for the
 * same claim serialise; the claim's live bookings are released first
 * (reason `repicked`) so picking the same place again is not a self-collision;
 * then, per place, `HoldResourceBooking` immediately followed by
 * `ConfirmResourceBooking` — the seat booking is never a clocked hold, it is
 * firm the moment the transaction commits (ADR-0060's second hold kind).
 *
 * **Who wins a race is the database's call.** The exclusion constraint
 * (ADR-0020) refuses the loser's insert with `23P01`; a lock cycle between
 * two pickers ends in `40P01`. Both surface here as a `placeIds` validation
 * error naming the place, and the loser's transaction rolls back whole —
 * no booking, claim still `unplaced`. `placeIds` are sorted and de-duplicated
 * before locking so two pickers touching the same two places lock them in
 * the same order. `HoldResourceBooking`'s own transaction is always nested
 * inside this one, so a real `40P01` reaches this method as Laravel's
 * `DeadlockException` (a `PDOException`, not a `QueryException` —
 * `ManagesTransactions::handleTransactionException()` wraps it precisely
 * because the nesting level is above one) rather than as the SQLSTATE
 * `isRaceFailure()` matches; both are caught here and treated the same,
 * a fact `resources:probe-seat-race` proved by racing real processes where
 * a single Pest transaction cannot.
 *
 * Eligibility is a query over the projection, never over the plan document
 * (seating design §6.2): a place is a non-deleted, non-blocked `resources`
 * row of a *published* plan of the claim's event whose category is one the
 * claim may choose.
 *
 * Authority is `authorize()` (R16): a system actor passes, a person must be the
 * claim's registrant in `registrant` mode or hold `resources.book-on-behalf` in
 * `operator` mode, and `$actorUserId` must be their own id. The console reaches
 * `operator` mode through `PlaceClaimForOperator`, which calls this Action with
 * `->handle()` inside its own authorised operation; `resources:assign-place` runs
 * it as the system actor `resources:assign-place` with no user (the design's §13).
 *
 * **A closed event is locked for the buyer** (D-RES-15, ADR-0092, #622): in
 * `registrant` mode a pick on an event that is concluded, archived or cancelled
 * is refused with `ClosedEventSeats::message()`; `operator` mode and the system
 * actor pass, because that is how an organiser corrects a closed event.
 *
 * A row ticket's claim is refused whole (ADR-0090 point 6, design §7.2): this
 * Action releases every booking before it books the new set, which would
 * unseat every holder of the row — the CLI's `resources:assign-place` and the
 * console's reseat included. A row is moved (`MoveRowClaim`) and a holder
 * picks inside it (`AssignPlaceToAdmission`).
 *
 * `SeatClaimPlaced` is deferred to the outermost commit through Platform's
 * `AfterCommit::dispatch()` (design §6.1 step 7): this Action is the outermost
 * transaction at every call site today, but nothing enforces that, and a
 * future caller that wraps it must not see the claim announced placed for a
 * pick its own rollback then undoes. The brand and the actor that are ambient
 * at the pick are restored around the delivery (R13).
 *
 * A refused pick is reported as `ResourceBookingRefused` so
 * `resource_bookings_total{outcome="refused"}` moves (ADR-0059) — but only
 * once `handle()`'s own try/catch has the exception back from `assign()`,
 * never from inside its transaction: a real deadlock or exclusion
 * violation leaves Postgres refusing every statement, the metrics
 * listener's brand-slug lookup included, until the rollback that unwinding
 * the transaction performs actually completes.
 */
final class AssignPlacesToRegistration implements AuthorizesRows, AuthorizingAction
{
    public const string ACTOR_REGISTRANT = SeatRace::ACTOR_REGISTRANT;

    public const string ACTOR_OPERATOR = SeatRace::ACTOR_OPERATOR;

    public const string REASON_REPICKED = SeatRace::REASON_REPICKED;

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * R16 (ADR-0015 step 3). A system actor passes (`resources:assign-place`,
     * `resources:probe-seat-race`). A person passes when they are the one the
     * pick is attributed to (`$actorUserId` is their own id) and, in
     * `registrant` mode, the claim's registrant; in `operator` mode they must
     * hold `resources.book-on-behalf`. The picker answers 404 for a stranger
     * before it ever dispatches, so this is the second line, not the first.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $claim = $arguments[0] ?? $arguments['claim'] ?? null;
        $actorType = $arguments[2] ?? $arguments['actorType'] ?? null;
        $actorUserId = $arguments[3] ?? $arguments['actorUserId'] ?? null;

        if (! $claim instanceof ResourceClaim) {
            return false;
        }

        if ($actor->type === ActorType::System) {
            return true;
        }

        if ($actor->type !== ActorType::User || $actorUserId !== $actor->id) {
            return false;
        }

        return match ($actorType) {
            SeatRace::ACTOR_REGISTRANT => $claim->registrant_user_id === $actor->id,
            SeatRace::ACTOR_OPERATOR => $actor->can(Permission::BookOnBehalf),
            default => false,
        };
    }

    /**
     * @param  list<string>  $placeIds
     * @param  string|null  $actorUserId  the person the pick is attributed to; `authorize()` has proven it is the actor
     * @return list<ResourceBooking>
     *
     * @throws ValidationException keyed `placeIds`
     */
    public function handle(ResourceClaim $claim, array $placeIds, string $actorType, ?string $actorUserId): array
    {
        if (! in_array($actorType, [SeatRace::ACTOR_REGISTRANT, SeatRace::ACTOR_OPERATOR], true)) {
            throw new InvalidArgumentException(sprintf('Unknown actor type [%s].', $actorType));
        }

        $placeIds = array_values(array_unique($placeIds));
        sort($placeIds);

        // Set by a race-shaped catch below, read once the transaction has
        // fully unwound (see the try/catch this method closes with): a real
        // deadlock or exclusion violation leaves Postgres refusing every
        // statement — including a metrics listener's own query — until the
        // rollback below completes, which `resources:probe-seat-race`'s
        // real process contention proved and a single-process Pest
        // transaction cannot.
        $raceRefusalReason = null;

        try {
            $bookings = $this->assign($claim, $placeIds, $actorType, $raceRefusalReason);
        } catch (ValidationException $e) {
            if ($raceRefusalReason !== null) {
                event(new ResourceBookingRefused(
                    brandId: $claim->brand_id,
                    eventId: $claim->event_id,
                    registrationId: $claim->registration_id,
                    reason: $raceRefusalReason,
                ));
            }

            throw $e;
        }

        return $bookings;
    }

    /**
     * @param  list<string>  $placeIds
     * @return list<ResourceBooking>
     */
    private function assign(ResourceClaim $claim, array $placeIds, string $actorType, ?string &$raceRefusalReason): array
    {
        return DB::transaction(function () use ($claim, $placeIds, $actorType, &$raceRefusalReason): array {
            $locked = ResourceClaim::withoutBrandScope()
                ->whereKey($claim->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->state === ClaimState::Released) {
                throw $this->refuse(__('This registration no longer holds a seat claim.'));
            }

            // A closed event's seats are locked for the buyer (D-RES-15,
            // ADR-0092); the organiser's mode and the system pass.
            if ($actorType === self::ACTOR_REGISTRANT) {
                ClosedEventSeats::refuse($locked->brand_id, $locked->event_id, 'placeIds');
            }

            // A row ticket is moved, never re-picked (ADR-0090 point 6, design
            // §7.2): releasing every booking first would unseat each holder.
            if ($locked->isRowClaim()) {
                throw $this->refuse(__('A row ticket is moved to another row, not re-picked seat by seat.'));
            }

            if ($placeIds === []) {
                throw $this->refuse(__('Choose at least one place.'));
            }

            if (count($placeIds) > $locked->quantity) {
                throw $this->refuse(trans_choice('{1} You may choose at most :count place.|[2,*] You may choose at most :count places.', $locked->quantity));
            }

            $places = $this->eligiblePlaces($locked, $placeIds);
            $ineligible = array_values(array_diff($placeIds, array_keys($places)));

            if ($ineligible !== []) {
                throw $this->refuse(__('Place :ref is not available for this registration.', [
                    'ref' => PlaceRef::of($ineligible[0], $locked->brand_id),
                ]));
            }

            $window = ResourceEventWindow::forEvent($locked->brand_id, $locked->event_id);

            if ($window === null) {
                throw $this->refuse(__('The event window is not projected yet; please try again later.'));
            }

            $this->releaseCurrentBookings($locked);

            $created = [];

            foreach ($placeIds as $placeId) {
                $place = $places[$placeId];

                try {
                    $booking = $this->hold->handle(
                        resource: $place,
                        holderType: ResourceBooking::HOLDER_REGISTRATION,
                        holderId: $locked->registration_id,
                        startsAt: $window->starts_at,
                        endsAt: $window->ends_at,
                        quantity: 1,
                        registrationId: $locked->registration_id,
                        claimId: $locked->id,
                    );

                    $created[] = $this->confirm->handle($booking);
                } catch (ResourceUnavailableException) {
                    $raceRefusalReason = 'unavailable';

                    throw $this->taken($place);
                } catch (DeadlockException) {
                    // A deadlock inside HoldResourceBooking's own nested
                    // transaction: Laravel already rolled that savepoint
                    // back and reports it as this PDOException subtype
                    // rather than the QueryException isRaceFailure() reads
                    // (see the class docblock). Always a race — hold then
                    // confirm never deadlocks with itself.
                    $raceRefusalReason = 'deadlock';

                    throw $this->taken($place);
                } catch (QueryException $exception) {
                    if (SeatRace::isRaceFailure($exception)) {
                        $raceRefusalReason = (string) $exception->getCode() === '40P01' ? 'deadlock' : 'unavailable';

                        throw $this->taken($place);
                    }

                    throw $exception;
                }
            }

            // The registrant's own pick answers the orga's move: the "orga
            // changed your seat" hint no longer applies (#279).
            $locked->state = ClaimState::Placed;

            if ($actorType === self::ACTOR_REGISTRANT) {
                $locked->operator_changed_at = null;
            }

            $locked->save();

            // Refresh the caller's instance so it reads what was written.
            $claim->setRawAttributes($locked->getAttributes(), true);

            $event = new SeatClaimPlaced(
                claimId: $locked->id,
                registrationId: $locked->registration_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                placeIds: $placeIds,
            );

            // Deferred to the outermost commit (design §6.1 step 7): see the
            // class docblock. AfterCommit restores the brand and the actor
            // that are ambient now around the deferred dispatch (R13).
            AfterCommit::dispatch($event);

            return $created;
        });
    }

    /**
     * The requested places that this claim may actually take, keyed by id.
     * Anything the query drops is ineligible for one of the listed reasons;
     * the caller reports the first missing one by ref.
     *
     * @param  list<string>  $placeIds
     * @return array<string, BookableResource>
     */
    private function eligiblePlaces(ResourceClaim $claim, array $placeIds): array
    {
        return app(EligiblePlaces::class)->forClaim($claim, $placeIds)->all();
    }

    /**
     * Every live booking this claim holds goes back before the new set is
     * taken (seating design §7.5 "Registrant re-picks"). Inside the same
     * transaction, so a refused re-pick leaves the old places in place.
     */
    private function releaseCurrentBookings(ResourceClaim $claim): void
    {
        $active = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->lockForUpdate()
            ->get();

        foreach ($active as $booking) {
            $this->release->handle($booking, BookingState::Released, self::REASON_REPICKED);
        }
    }

    private function taken(Resource $place): ValidationException
    {
        return $this->refuse(__('Place :ref has just been taken by someone else.', [
            'ref' => $place->ref ?? $place->label,
        ]));
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['placeIds' => $message]);
    }
}
