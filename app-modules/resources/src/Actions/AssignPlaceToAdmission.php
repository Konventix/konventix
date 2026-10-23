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
use Konventix\Resources\Enums\SeatingMode;
use Konventix\Resources\Events\ResourceBookingRefused;
use Konventix\Resources\Events\SeatClaimPlaced;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\ClosedEventSeats;
use Konventix\Resources\Support\EligiblePlaces;
use Konventix\Resources\Support\PlaceRef;
use Konventix\Resources\Support\SeatRace;

/**
 * Seats one admission on one place (#292 §6.3) — the pick path behind the
 * per-ticket picker, beside `AssignPlacesToRegistration`, which keeps the
 * registration-level path for the console reseat, the CLI and a claim
 * whose registration has no admissions in the read model.
 *
 * Same transaction discipline as its sibling: the claim row is locked so
 * two picks on the same group serialise; the admission's own live booking
 * is released first (`repicked`) so re-choosing the same place is not a
 * self-collision; the place is held and confirmed in one go. The database
 * decides every race — `23P01` for a place somebody else took, `23505` on
 * `resource_bookings_one_place_per_admission` for a second place for the
 * same ticket, `40P01` for a lock cycle — and each surfaces as the
 * `placeIds` validation error naming the place.
 *
 * The cap is the claim's `quantity`, counted across the claim's occupying
 * bookings bound to *other* admissions plus its unbound ones. One
 * exception: picking a place the claim already holds **unbound** rebinds
 * it — "this seat is this ticket's" — which is also how bookings made
 * before this Action existed migrate onto tickets.
 *
 * A null place gives the seat up. The claim goes back to `unplaced` only
 * when no booking of it remains.
 *
 * Authority is `authorize()` (R16): the claim's registrant (the manager)
 * **or** the admission's holder in `registrant` mode, a holder of
 * `resources.book-on-behalf` in `operator` mode, any system actor. Last write
 * wins by construction.
 *
 * **A closed event is locked** (D-RES-15, ADR-0092, #622): in `registrant`
 * mode — the buyer's and the holder's pick, change or giving up, in a row too —
 * an event that is concluded, archived or cancelled refuses with
 * `ClosedEventSeats::message()`. `operator` mode (`PlaceClaimForOperator`,
 * `TransferResourceBooking`) and the system actor pass.
 *
 * **A row ticket's claim** (ADR-0090, design §7.1, D-RES-12) picks inside its
 * row and nowhere else, and never frees a place of it. In `registrant` mode
 * only the ticket's **holder** picks — the buyer for a ticket they hold
 * themselves; an unassigned ticket is handed out first. A place is free for
 * the holder while the claim holds it **unbound**: the rebind branch above is
 * the pick, a place bound to another holder is taken (swapping is the
 * organiser's, `SwapRowSeats`). Moving re-holds the old place unbound first
 * and giving up does the same (`UnbindRowSeat`), so the row never has a free
 * place and the cap — the row's seat count — is never reached by a pick.
 */
final class AssignPlaceToAdmission implements AuthorizesRows, AuthorizingAction
{
    public const string ACTOR_REGISTRANT = AssignPlacesToRegistration::ACTOR_REGISTRANT;

    public const string ACTOR_OPERATOR = AssignPlacesToRegistration::ACTOR_OPERATOR;

    public const string REASON_REPICKED = AssignPlacesToRegistration::REASON_REPICKED;

    public const string REASON_GIVEN_UP = 'given_up';

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
        private readonly UnbindRowSeat $unbind,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * R16 (ADR-0015 step 3), the ticket's variant of
     * `AssignPlacesToRegistration::authorize()`: a system actor passes; a
     * person must be the one the pick is attributed to and, in `registrant`
     * mode, the claim's registrant (the manager) **or** the admission's holder
     * — for a row ticket's claim the holder alone (D-RES-12: the buyer does not
     * pick for another holder); in `operator` mode they must hold
     * `resources.book-on-behalf`.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $claim = $arguments[0] ?? $arguments['claim'] ?? null;
        $admission = $arguments[1] ?? $arguments['admission'] ?? null;
        $actorType = $arguments[3] ?? $arguments['actorType'] ?? null;
        $actorUserId = $arguments[4] ?? $arguments['actorUserId'] ?? null;

        if (! $claim instanceof ResourceClaim || ! $admission instanceof ResourceAdmission) {
            return false;
        }

        if ($actor->type === ActorType::System) {
            return true;
        }

        if ($actor->type !== ActorType::User || $actorUserId !== $actor->id) {
            return false;
        }

        return match ($actorType) {
            SeatRace::ACTOR_REGISTRANT => $claim->isRowClaim()
                ? $admission->holder_user_id === $actor->id
                : $claim->registrant_user_id === $actor->id || $admission->holder_user_id === $actor->id,
            SeatRace::ACTOR_OPERATOR => $actor->can(Permission::BookOnBehalf),
            default => false,
        };
    }

    /**
     * @param  string|null  $actorUserId  the person the pick is attributed to; `authorize()` has proven it is the actor
     *
     * @throws ValidationException keyed `placeIds`
     */
    public function handle(ResourceClaim $claim, ResourceAdmission $admission, ?string $placeId, string $actorType, ?string $actorUserId): ?ResourceBooking
    {
        if (! in_array($actorType, [self::ACTOR_REGISTRANT, self::ACTOR_OPERATOR], true)) {
            throw new InvalidArgumentException(sprintf('Unknown actor type [%s].', $actorType));
        }

        $raceRefusalReason = null;

        try {
            return $this->assign($claim, $admission, $placeId, $actorType, $actorUserId, $raceRefusalReason);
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
    }

    private function assign(ResourceClaim $claim, ResourceAdmission $admission, ?string $placeId, string $actorType, ?string $actorUserId, ?string &$raceRefusalReason): ?ResourceBooking
    {
        return DB::transaction(function () use ($claim, $admission, $placeId, $actorType, $actorUserId, &$raceRefusalReason): ?ResourceBooking {
            $locked = ResourceClaim::withoutBrandScope()
                ->whereKey($claim->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->state === ClaimState::Released) {
                throw $this->refuse(__('This registration no longer holds a seat claim.'));
            }

            // A closed event's seats are locked for the buyer and the holder:
            // picking, changing and giving a seat up alike, in a row too
            // (D-RES-15, ADR-0092). The organiser's mode and the system pass.
            if ($actorType === self::ACTOR_REGISTRANT) {
                ClosedEventSeats::refuse($locked->brand_id, $locked->event_id, 'placeIds');
            }

            if ($locked->seating_mode === SeatingMode::Assign && $actorType !== self::ACTOR_OPERATOR) {
                throw $this->refuse(__('Your seat will be assigned by the organiser.'));
            }

            if ($admission->registration_id !== $locked->registration_id || $admission->isRevoked()) {
                throw $this->refuse(__('This ticket cannot be seated on this registration.'));
            }

            if ($locked->isRowClaim()) {
                return $this->assignInRow($locked, $claim, $admission, $placeId, $actorType, $actorUserId, $raceRefusalReason);
            }

            $this->releaseOwnBooking($locked, $admission);

            if ($placeId === null) {
                $this->settleClaimState($locked, $claim);

                return null;
            }

            $place = $this->eligiblePlace($locked, $placeId);

            if ($place === null) {
                throw $this->refuse(__('Place :ref is not available for this registration.', [
                    'ref' => PlaceRef::of($placeId, $locked->brand_id),
                ]));
            }

            // The group's own unbound booking on this place, if any: taken
            // over rather than refused, and it never counts against the cap.
            $unbound = ResourceBooking::withoutBrandScope()
                ->where('claim_id', $locked->id)
                ->where('resource_id', $place->id)
                ->whereNull('admission_id')
                ->whereIn('state', BookingState::occupyingValues())
                ->lockForUpdate()
                ->first();

            if ($unbound !== null) {
                $this->release->handle($unbound, BookingState::Released, self::REASON_REPICKED);
            } elseif ($this->occupiedByOthers($locked) >= $locked->quantity) {
                throw $this->refuse(__("Your group's seat allowance is used up."));
            }

            $window = ResourceEventWindow::forEvent($locked->brand_id, $locked->event_id);

            if ($window === null) {
                throw $this->refuse(__('The event window is not projected yet; please try again later.'));
            }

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
                    admissionId: $admission->id,
                );

                $confirmed = $this->confirm->handle($booking);
            } catch (ResourceUnavailableException) {
                $raceRefusalReason = 'unavailable';

                throw $this->taken($place);
            } catch (DeadlockException) {
                $raceRefusalReason = 'deadlock';

                throw $this->taken($place);
            } catch (QueryException $exception) {
                if (SeatRace::isRaceFailure($exception)
                    || str_contains($exception->getMessage(), 'resource_bookings_one_place_per_admission')) {
                    $raceRefusalReason = (string) $exception->getCode() === '40P01' ? 'deadlock' : 'unavailable';

                    throw $this->taken($place);
                }

                throw $exception;
            }

            $locked->state = ClaimState::Placed;

            // The registrant's own pick answers the orga's move: the "orga
            // changed your seat" hint no longer applies (#279).
            if ($actorType === self::ACTOR_REGISTRANT) {
                $locked->operator_changed_at = null;
            }

            $locked->save();
            $claim->setRawAttributes($locked->getAttributes(), true);

            AfterCommit::dispatch(new SeatClaimPlaced(
                claimId: $locked->id,
                registrationId: $locked->registration_id,
                eventId: $locked->event_id,
                brandId: $locked->brand_id,
                placeIds: [$place->id],
            ));

            return $confirmed;
        });
    }

    /**
     * The pick inside a row (design §7.1): only an unbound place of the
     * claim's own row; the old place is unbound first, never freed.
     */
    private function assignInRow(ResourceClaim $locked, ResourceClaim $claim, ResourceAdmission $admission, ?string $placeId, string $actorType, ?string $actorUserId, ?string &$raceRefusalReason): ?ResourceBooking
    {
        if ($actorType === self::ACTOR_REGISTRANT && ($admission->holder_user_id === null || $admission->holder_user_id !== $actorUserId)) {
            throw $this->refuse(__('Only the holder of a ticket picks its seat in the row. Hand the ticket out first.'));
        }

        if ($locked->seat_row_id === null || $locked->state !== ClaimState::Placed) {
            throw $this->refuse(__('This row ticket has no row at the moment.'));
        }

        $own = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $locked->id)
            ->where('admission_id', $admission->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->lockForUpdate()
            ->first();

        if ($placeId === null) {
            if ($own !== null) {
                $this->unbind->handle($own, self::REASON_GIVEN_UP);
            }

            return null;
        }

        if ($own !== null && $own->resource_id === $placeId) {
            return $own;
        }

        $place = $this->eligiblePlace($locked, $placeId);

        if ($place === null) {
            throw $this->refuse(__('Place :ref is not in your row.', [
                'ref' => PlaceRef::of($placeId, $locked->brand_id),
            ]));
        }

        $unbound = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $locked->id)
            ->where('resource_id', $place->id)
            ->whereNull('admission_id')
            ->whereIn('state', BookingState::occupyingValues())
            ->lockForUpdate()
            ->first();

        if ($unbound === null) {
            throw $this->refuse(__('Place :ref is taken by another holder of the row; the organiser can swap seats.', [
                'ref' => $place->ref ?? $place->label,
            ]));
        }

        // The old place goes back to the row first: the one-place-per-ticket
        // index would refuse the new seat while the old one still names the
        // ticket.
        if ($own !== null) {
            $this->unbind->handle($own, self::REASON_REPICKED);
        }

        $wasConfirmed = $unbound->state === BookingState::Confirmed;
        $this->release->handle($unbound, BookingState::Released, self::REASON_REPICKED);

        try {
            $booking = $this->hold->handle(
                resource: $place,
                holderType: ResourceBooking::HOLDER_REGISTRATION,
                holderId: $locked->registration_id,
                startsAt: $unbound->starts_at,
                endsAt: $unbound->ends_at,
                quantity: 1,
                registrationId: $locked->registration_id,
                claimId: $locked->id,
                admissionId: $admission->id,
                holdMinutes: 0,
            );

            $bound = $wasConfirmed ? $this->confirm->handle($booking) : $booking;
        } catch (ResourceUnavailableException) {
            $raceRefusalReason = 'unavailable';

            throw $this->taken($place);
        } catch (DeadlockException) {
            $raceRefusalReason = 'deadlock';

            throw $this->taken($place);
        } catch (QueryException $exception) {
            if (SeatRace::isRaceFailure($exception)
                || str_contains($exception->getMessage(), 'resource_bookings_one_place_per_admission')) {
                $raceRefusalReason = (string) $exception->getCode() === '40P01' ? 'deadlock' : 'unavailable';

                throw $this->taken($place);
            }

            throw $exception;
        }

        if ($actorType === self::ACTOR_REGISTRANT) {
            $locked->operator_changed_at = null;
            $locked->save();
        }

        $claim->setRawAttributes($locked->getAttributes(), true);

        AfterCommit::dispatch(new SeatClaimPlaced(
            claimId: $locked->id,
            registrationId: $locked->registration_id,
            eventId: $locked->event_id,
            brandId: $locked->brand_id,
            placeIds: [$place->id],
        ));

        return $bound;
    }

    private function releaseOwnBooking(ResourceClaim $claim, ResourceAdmission $admission): void
    {
        $own = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->where('admission_id', $admission->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->lockForUpdate()
            ->get();

        foreach ($own as $booking) {
            $this->release->handle($booking, BookingState::Released, self::REASON_REPICKED);
        }
    }

    /**
     * Occupying bookings of the claim that are not this admission's own —
     * other tickets' and the unbound ones — which is what the allowance
     * has already spent.
     */
    private function occupiedByOthers(ResourceClaim $claim): int
    {
        return ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->count();
    }

    private function settleClaimState(ResourceClaim $locked, ResourceClaim $claim): void
    {
        $state = $this->occupiedByOthers($locked) > 0 ? ClaimState::Placed : ClaimState::Unplaced;

        $locked->forceFill(['state' => $state])->save();
        $claim->setRawAttributes($locked->getAttributes(), true);
    }

    private function eligiblePlace(ResourceClaim $claim, string $placeId): ?Resource
    {
        return app(EligiblePlaces::class)->forClaim($claim, [$placeId])->first();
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
