<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\PublicPlaceState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Which places of a published plan are free, occupied or blocked (D-RES-07),
 * keyed by element ULID — and nothing about who occupies one: no
 * registration, claim, admission or user id, no held-versus-booked split.
 * Computed from the same three-second shared map the picker reads
 * (`Support\ComputePlanAvailability`), never from the plan document.
 */
#[TypeScript]
final class PublicSeatplanOccupancyData extends Data
{
    /**
     * @param  array<string, PublicPlaceState>  $places
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $planId,

        /** @var array<string, PublicPlaceState> */
        public readonly array $places,
    ) {}
}
