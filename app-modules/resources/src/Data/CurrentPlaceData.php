<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * A place a claim holds now, with the ticket it is bound to (null for a
 * registration-level seat): the placement dialog submits these too, because a
 * placement replaces all of a claim's bookings.
 */
final class CurrentPlaceData extends Data
{
    public function __construct(
        public readonly string $placeId,
        public readonly string $ref,
        public readonly ?string $zone,
        public readonly string $category,
        public readonly ?string $admissionId,
    ) {}
}
