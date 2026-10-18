<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The console roster board of one event (design §4.1), built by
 * `Roster\RosterAssembler`. `teams` and `summary` ignore the filters; `shifts`
 * is filtered and sorted by (programme day, start).
 */
#[TypeScript]
final class RosterData extends Data
{
    /**
     * @param  array<int, RosterTeamData>  $teams
     * @param  array<int, RosterShiftData>  $shifts
     */
    public function __construct(
        public readonly RosterEventData $event,
        /** @var array<int, RosterTeamData> */
        #[DataCollectionOf(RosterTeamData::class)]
        public readonly array $teams,
        /** @var array<int, RosterShiftData> */
        #[DataCollectionOf(RosterShiftData::class)]
        public readonly array $shifts,
        public readonly RosterSummaryData $summary,
        public readonly RosterPermissionsData $can,
        public readonly string $viewerUserId,
    ) {}
}
