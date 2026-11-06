<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The seat figures of one plan: `free` is the places that are neither
 * blocked, booked nor held.
 */
#[TypeScript]
final class PlanSeatStatsData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $floorLabel,
        public readonly int $places,
        public readonly int $booked,
        public readonly int $held,
        public readonly int $blocked,
        public readonly int $free,
    ) {}
}
