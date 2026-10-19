<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\SeatReleasedByOperator;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\OnBehalfCapability;
use Konventix\Resources\Support\SeatRace;

/**
 * The orga gives one seat of a registration back (#279). Booking and claim
 * are locked, the booking released with reason `operator_released_seat`;
 * the claim goes back to `unplaced` when no occupying booking of it is left.
 */
final class ReleaseSeatForOperator
{
    public const string REASON = 'operator_released_seat';

    public function __construct(
        private readonly ReleaseResourceBooking $release,
        private readonly OnBehalfCapability $capability,
    ) {}

    /**
     * @throws ValidationException keyed `placeIds`
     * @throws AuthorizationException
     */
    public function handle(ResourceBooking $booking, string $actorUserId): void
    {
        if (! $this->capability->holds($booking->brand_id, $actorUserId, Permission::ReleaseBookings)) {
            throw new AuthorizationException(sprintf('Releasing a seat needs %s.', Permission::ReleaseBookings->value));
        }

        if ($booking->claim_id === null) {
            throw $this->refuse(__('This seat is no longer booked.'));
        }

        $ref = (string) ((($place = BookableResource::withoutBrandScope()->withTrashed()->find($booking->resource_id)) !== null) ? ($place->ref ?? $place->label) : $booking->resource_id);

        try {
            DB::transaction(function () use ($booking, $actorUserId): void {
                // Claim first, then the booking: the order the pick Actions
                // lock in, so the two cannot deadlock on each other.
                $claim = ResourceClaim::withoutBrandScope()->whereKey($booking->claim_id)->lockForUpdate()->firstOrFail();
                $locked = ResourceBooking::withoutBrandScope()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

                if (! in_array($locked->state, [BookingState::Held, BookingState::Confirmed], true) || $locked->claim_id !== $claim->id) {
                    throw $this->refuse(__('This seat is no longer booked.'));
                }

                if ($claim->state === ClaimState::Released) {
                    throw $this->refuse(__('This registration no longer holds a seat claim.'));
                }

                $place = BookableResource::withoutBrandScope()->withTrashed()->findOrFail($locked->resource_id);

                $this->release->handle($locked, BookingState::Released, self::REASON);

                $remaining = ResourceBooking::withoutBrandScope()
                    ->where('claim_id', $claim->id)
                    ->whereIn('state', BookingState::occupyingValues())
                    ->count();

                $claim->forceFill([
                    'state' => $remaining > 0 ? ClaimState::Placed : ClaimState::Unplaced,
                    'operator_changed_at' => now(),
                ])->save();

                $event = new SeatReleasedByOperator(
                    brandId: $claim->brand_id,
                    eventId: $claim->event_id,
                    registrationId: $claim->registration_id,
                    claimId: $claim->id,
                    ref: (string) ($place->ref ?? $place->label),
                    actorUserId: $actorUserId,
                );
                AfterCommit::dispatch($event);
            });
        } catch (DeadlockException) {
            throw $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
        } catch (QueryException $exception) {
            if (SeatRace::isRaceFailure($exception)) {
                throw $this->refuse(__('The seat on place :ref is being changed by someone else; please try again.', ['ref' => $ref]));
            }

            throw $exception;
        }
    }

    private function refuse(string $message): ValidationException
    {
        return ValidationException::withMessages(['placeIds' => $message]);
    }
}
