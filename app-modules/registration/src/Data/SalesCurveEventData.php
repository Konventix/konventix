<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One event's cumulative confirmed tickets on the sales-curve card (#514),
 * one value per day of the card's `days`, from the first; the next event's
 * values stop at today. `total` is the last value.
 */
#[TypeScript]
final class SalesCurveEventData extends Data
{
    /**
     * @param  array<int, int>  $cumulative
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly int $total,
        /** @var array<int, int> */
        public readonly array $cumulative,
    ) {}
}
