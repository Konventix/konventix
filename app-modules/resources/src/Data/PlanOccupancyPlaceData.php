<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\PlaceState;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One place as the console sees it (design §8.2 `occupancy`): the same
 * state the picker gets plus who holds it: the registration by id and, for
 * the inspector, the occupant's name (resolved by the module that owns names
 * through `UserDirectory`, null when out of reach) and the registration's
 * console URL.
 *
 * `competitionEntries` (F3d, D-RES-05) are the occupant's competitions at the
 * event — team, competition and status, most current first — for the team and
 * status overlays of the organiser's plan view. Filled only on that view's
 * path (`view-resources`); the editor's occupancy leaves the list empty, and
 * no public answer ever carries this class.
 *
 * `seatRow` (ADR-0090, D-RES-14) is set for a place a row ticket holds: its row,
 * group name and whether the seat is picked. The seat of an unpicked place is
 * the row's, so `holderName` is null there and the plan says "seat not picked".
 */
#[TypeScript]
final class PlanOccupancyPlaceData extends Data
{
    /**
     * @param  list<SeatCompetitionEntryData>  $competitionEntries
     */
    public function __construct(
        public readonly PlaceState $state,
        public readonly ?string $holderType,
        public readonly ?string $registrationId,
        public readonly ?string $bookingId,
        public readonly ?string $holderName = null,
        public readonly ?string $holderUsername = null,
        public readonly ?string $registrationUrl = null,
        #[DataCollectionOf(SeatCompetitionEntryData::class)]
        public readonly array $competitionEntries = [],
        public readonly ?PlanOccupancySeatRowData $seatRow = null,
    ) {}
}
