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
 *
 * A place a row ticket holds is `blocked` here, whoever holds it, and
 * `rowBlocks` says which blocked places are one row ticket's (ADR-0090,
 * D-RES-14) — with the buyer's group name only while the event's switch is on,
 * like the handles. The names may then also sit on blocked places: the picked
 * seats of such a row, and never an unpicked one.
 */
#[TypeScript]
final class PublicSeatplanOccupancyData extends Data
{
    /**
     * @param  array<string, PublicPlaceState>  $places
     * @param  array<string, PublicSeatNameData>  $names
     * @param  list<PublicRowBlockData>  $rowBlocks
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

        /** @var list<PublicRowBlockData> */
        #[DataCollectionOf(PublicRowBlockData::class)]
        public readonly array $rowBlocks = [],
    ) {}
}
