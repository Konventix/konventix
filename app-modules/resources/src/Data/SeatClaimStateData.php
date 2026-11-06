<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * Where a seat claim stands after an organiser's write (#739): the answer of
 * the token API's place, move, swap, transfer, release and group-name calls,
 * so a client does not read the plan again to see the result. Ids and place
 * references only: no names (the reads that name people are audited as such).
 *
 * `unpickedAdmissionIds` is filled by a row move: the tickets whose seat did
 * not survive it and whose holders were told.
 */
final class SeatClaimStateData extends Data
{
    /**
     * @param  list<ClaimSeatData>  $seats
     * @param  list<string>  $unpickedAdmissionIds
     */
    public function __construct(
        public readonly string $id,
        public readonly string $registrationId,
        public readonly string $state,
        public readonly int $quantity,
        public readonly ?string $seatRowId,
        public readonly ?string $groupName,
        #[DataCollectionOf(ClaimSeatData::class)]
        public readonly array $seats,
        public readonly array $unpickedAdmissionIds = [],
    ) {}

    /**
     * @param  list<string>  $unpickedAdmissionIds
     */
    public static function ofClaim(ResourceClaim|string $claim, array $unpickedAdmissionIds = []): self
    {
        $claim = ResourceClaim::withoutBrandScope()->whereKey($claim instanceof ResourceClaim ? $claim->getKey() : $claim)->firstOrFail();

        $bookings = ResourceBooking::withoutBrandScope()
            ->where('claim_id', $claim->id)
            ->whereIn('state', BookingState::occupyingValues())
            ->orderBy('id')
            ->get();

        $places = BookableResource::withoutBrandScope()->withTrashed()
            ->whereIn('id', $bookings->pluck('resource_id')->all())
            ->get()
            ->keyBy('id');

        return new self(
            id: $claim->id,
            registrationId: $claim->registration_id,
            state: $claim->state->value,
            quantity: $claim->quantity,
            seatRowId: $claim->seat_row_id,
            groupName: $claim->group_name,
            seats: array_values($bookings->map(static fn (ResourceBooking $booking): ClaimSeatData => new ClaimSeatData(
                bookingId: $booking->id,
                placeId: $booking->resource_id,
                ref: (string) (($place = $places->get($booking->resource_id))->ref ?? $place->label),
                admissionId: $booking->admission_id,
                state: $booking->state->value,
            ))->all()),
            unpickedAdmissionIds: $unpickedAdmissionIds,
        );
    }
}
