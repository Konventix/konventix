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
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\SeatReseatedByOperator;
use Konventix\Resources\Exceptions\ResourceUnavailableException;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\EligiblePlaces;
use Konventix\Resources\Support\SeatRace;

/**
 * The orga moves one seat booking to another place (#279): release with
 * reason `reseated`, then hold plus confirm on the target for the same
 * claim, registration and ticket — one transaction, so a refused target
 * leaves the old seat in place. Unlike the pick path it touches only this
 * booking: the other seats of a group stay where they are.
 *
 * A target occupied before we even try is refused as "already taken"; the
 * exclusion constraint stays the final word and reports a lost race as
 * "just been taken".
 *
 * A row ticket's seat moves only inside its row (ADR-0090, design §7.2): a
 * holder's seat goes onto another place the row holds unbound — the pick's
 * rebind (`AssignPlaceToAdmission` in `operator` mode), the old place
 * re-held unbound — and a place outside the row, or one another holder sits
 * on, is refused. An unpicked seat of the row stays the row's; the row as a
 * whole is moved (`MoveRowClaim`).
 */
final class TransferResourceBooking implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public const string REASON_RESEATED = 'reseated';

    public function __construct(
        private readonly HoldResourceBooking $hold,
        private readonly ConfirmResourceBooking $confirm,
        private readonly ReleaseResourceBooking $release,
        private readonly EligiblePlaces $eligiblePlaces,
        private readonly AssignPlaceToAdmission $assignToAdmission,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::BookOnBehalf;
    }

    /**
     * The booking and the target place must both lie in the console scope
     * (the controller looks the target up inside the booking's brand).
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        // The person the change is attributed to is the actor (as for the seat picks, R16);
        // a UI flag asks `can()` on the row alone, with no attribution to compare.
        $attributedTo = $arguments[2] ?? $arguments['actorUserId'] ?? null;

        if ($actor->type === ActorType::User && $attributedTo !== null && $attributedTo !== $actor->id) {
            return false;
        }

        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException keyed `placeIds`
     */
    public function handle(ResourceBooking $booking, BookableResource $target, ?string $actorUserId): ResourceBooking
    {
        if ($booking->claim_id === null) {
            throw $this->refuse(__('This seat is no longer booked.'));
        }

        $targetRef = (string) ($target->ref ?? $target->label);

        try {
            return $this->transfer($booking, $target, $actorUserId);
        } catch (DeadlockException) {
            throw $this->changing($targetRef);
        } catch (QueryException $exception) {
            if (SeatRace::isRaceFailure($exception)) {
                throw $this->changing($targetRef);
            }

            throw $exception;
        }
    }

    private function transfer(ResourceBooking $booking, BookableResource $target, ?string $actorUserId): ResourceBooking
    {
        return DB::transaction(function () use ($booking, $target, $actorUserId): ResourceBooking {
            // Claim first, then the booking: the order the pick Actions lock
            // in, so a concurrent pick on the same claim cannot deadlock.
            $claim = ResourceClaim::withoutBrandScope()->whereKey($booking->claim_id)->lockForUpdate()->firstOrFail();
            $locked = ResourceBooking::withoutBrandScope()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->state, [BookingState::Held, BookingState::Confirmed], true) || $locked->claim_id !== $claim->id) {
                throw $this->refuse(__('This seat is no longer booked.'));
            }

            $from = BookableResource::withoutBrandScope()->withTrashed()->findOrFail($locked->resource_id);
            $ref = (string) ($target->ref ?? $target->label);

            if ($locked->resource_id === $target->getKey()) {
                throw $this->refuse(__('The seat is already on place :ref.', ['ref' => $ref]));
            }

            if ($claim->isRowClaim()) {
                return $this->transferInRow($claim, $locked, $from, $target, $ref, $actorUserId);
            }

            if ($this->eligiblePlaces->forClaim($claim, [(string) $target->getKey()])->isEmpty()) {
                throw $this->refuse(__('Place :ref is not available for this registration.', ['ref' => $ref]));
            }

            $occupied = ResourceBooking::withoutBrandScope()
                ->where('resource_id', $target->getKey())
                ->whereIn('state', BookingState::occupyingValues())
                ->exists();

            if ($occupied) {
                throw $this->refuse(__('Place :ref is already taken.', ['ref' => $ref]));
            }

            $window = ResourceEventWindow::forEvent($claim->brand_id, $claim->event_id)
                ?? throw $this->refuse(__('The event window is not projected yet; please try again later.'));

            $this->release->handle($locked, BookingState::Released, self::REASON_RESEATED);

            try {
                $new = $this->confirm->handle($this->hold->handle(
                    resource: $target,
                    holderType: ResourceBooking::HOLDER_REGISTRATION,
                    holderId: $claim->registration_id,
                    startsAt: $window->starts_at,
                    endsAt: $window->ends_at,
                    quantity: 1,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    admissionId: $locked->admission_id,
                ));
            } catch (ResourceUnavailableException|DeadlockException) {
                throw $this->taken($ref);
            } catch (QueryException $exception) {
                if (SeatRace::isRaceFailure($exception)
                    || str_contains($exception->getMessage(), 'resource_bookings_one_place_per_admission')) {
                    throw $this->taken($ref);
                }

                throw $exception;
            }

            $claim->forceFill(['state' => ClaimState::Placed, 'operator_changed_at' => now()])->save();

            $event = new SeatReseatedByOperator(
                brandId: $claim->brand_id,
                eventId: $claim->event_id,
                registrationId: $claim->registration_id,
                claimId: $claim->id,
                fromRef: (string) ($from->ref ?? $from->label),
                toRef: $ref,
                actorUserId: $actorUserId,
            );
            AfterCommit::dispatch($event);

            return $new;
        });
    }

    /**
     * A holder's seat onto another unbound place of the same row.
     */
    private function transferInRow(ResourceClaim $claim, ResourceBooking $locked, BookableResource $from, BookableResource $target, string $ref, ?string $actorUserId): ResourceBooking
    {
        if ($locked->admission_id === null) {
            throw $this->refuse(__('An unpicked seat belongs to the row; move the whole row instead.'));
        }

        if ($target->seat_row_id === null || $target->seat_row_id !== $claim->seat_row_id) {
            throw $this->refuse(__('A row ticket\'s seat moves only inside its row; :ref is not in it.', ['ref' => $ref]));
        }

        $admission = ResourceAdmission::withoutBrandScope()
            ->where('brand_id', $claim->brand_id)
            ->whereKey($locked->admission_id)
            ->first();

        if ($admission === null) {
            throw $this->refuse(__('This ticket cannot be seated on this registration.'));
        }

        $new = $this->assignToAdmission->handle($claim, $admission, (string) $target->getKey(), AssignPlaceToAdmission::ACTOR_OPERATOR, $actorUserId)
            ?? throw $this->refuse(__('This seat is no longer booked.'));

        $claim->forceFill(['operator_changed_at' => now()])->save();

        AfterCommit::dispatch(new SeatReseatedByOperator(
            brandId: $claim->brand_id,
            eventId: $claim->event_id,
            registrationId: $claim->registration_id,
            claimId: $claim->id,
            fromRef: (string) ($from->ref ?? $from->label),
            toRef: $ref,
            actorUserId: $actorUserId,
        ));

        return $new;
    }

    private function changing(string $ref): ValidationException
    {
        return $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
    }

    private function taken(string $ref): ValidationException
    {
        return $this->refuse(__('Place :ref has just been taken by someone else.', ['ref' => $ref]));
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['placeIds' => $message]);
    }
}
