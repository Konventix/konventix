<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\PlaceState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One place as the console sees it (design §8.2 `occupancy`): the same
 * state the picker gets plus who holds it: the registration by id and, for
 * the inspector, the occupant's name (resolved by the module that owns names
 * through `UserDirectory`, null when out of reach) and the registration's
 * console URL.
 */
#[TypeScript]
final class PlanOccupancyPlaceData extends Data
{
    public function __construct(
        public readonly PlaceState $state,
        public readonly ?string $holderType,
        public readonly ?string $registrationId,
        public readonly ?string $bookingId,
        public readonly ?string $holderName = null,
        public readonly ?string $registrationUrl = null,
    ) {}
}
