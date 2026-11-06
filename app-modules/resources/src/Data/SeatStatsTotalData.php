<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;

/**
 * The seat figures summed over an event's published plans.
 */
final class SeatStatsTotalData extends Data
{
    public function __construct(
        public readonly int $places,
        public readonly int $booked,
        public readonly int $held,
        public readonly int $blocked,
        public readonly int $free,
    ) {}
}
