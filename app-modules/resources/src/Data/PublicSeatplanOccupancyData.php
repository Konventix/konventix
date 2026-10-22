<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\PublicPlaceState;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Which places of a published plan are free, occupied or blocked (D-RES-07),
 * keyed by element ULID — and nothing about who occupies one: no
 * registration, claim, admission or user id, no held-versus-booked split.
 * Computed from the same three-second shared map the picker reads
 * (`Support\ComputePlanAvailability`), never from the plan document.
 *
 * The one thing it may say of an occupant is a handle (ADR-0089): `names`
 * holds the places whose person opted in, at an event whose organizer lets
 * names show, and is empty otherwise. It rides in this answer rather than a
 * longer-lived one of its own so a name can never outlast the occupancy it
 * belongs to — a place that changes hands loses the name in the same few
 * seconds. `namesEnabled` is the event's switch alone, so the page can say
 * that names are shown when none has been given yet.
 */
#[TypeScript]
final class PublicSeatplanOccupancyData extends Data
{
    /**
     * @param  array<string, PublicPlaceState>  $places
     * @param  array<string, PublicSeatNameData>  $names
     */
    public function __construct(
        public readonly string $eventId,
        public readonly string $planId,

        /** @var array<string, PublicPlaceState> */
        public readonly array $places,

        public readonly bool $namesEnabled = false,

        /** @var array<string, PublicSeatNameData> */
        #[DataCollectionOf(PublicSeatNameData::class)]
        public readonly array $names = [],
    ) {}
}
