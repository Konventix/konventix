<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Models\Resource as BookableResource;
use Konventix\Resources\Models\ResourceBooking;
use Spatie\LaravelData\Data;

/**
 * An organiser's reservation of one place (design §7.3): the booking that
 * holds it, answered by the token API's reserve call.
 */
final class PlaceReservationData extends Data
{
    public function __construct(
        public readonly string $bookingId,
        public readonly string $placeId,
        public readonly string $ref,
        public readonly string $state,
    ) {}

    public static function of(ResourceBooking $booking, BookableResource $place): self
    {
        return new self(
            bookingId: (string) $booking->getKey(),
            placeId: (string) $place->getKey(),
            ref: (string) ($place->ref ?? $place->label),
            state: $booking->state->value,
        );
    }
}
