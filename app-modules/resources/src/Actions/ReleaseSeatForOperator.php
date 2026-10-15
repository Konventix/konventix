<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Events\SeatReleasedByOperator;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Support\OnBehalfCapability;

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

        DB::transaction(function () use ($booking, $actorUserId): void {
            $locked = ResourceBooking::withoutBrandScope()->whereKey($booking->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->state, [BookingState::Held, BookingState::Confirmed], true) || $locked->claim_id === null) {
                throw ValidationException::withMessages(['placeIds' => __('This seat is no longer booked.')]);
            }

            $claim = ResourceClaim::withoutBrandScope()->whereKey($locked->claim_id)->lockForUpdate()->firstOrFail();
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
            DB::afterCommit(static fn () => event($event));
        });
    }
}
