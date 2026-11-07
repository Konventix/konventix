<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * One occupying seat of a claim, as the token API's seat writes answer it:
 * the booking (what a transfer or a release names), the place, and the ticket
 * it is bound to (null for an unpicked row seat or a registration-level seat).
 */
final class ClaimSeatData extends Data
{
    public function __construct(
        public readonly string $bookingId,
        public readonly string $placeId,
        public readonly string $ref,
        public readonly ?string $admissionId,
        public readonly string $state,
    ) {}
}
