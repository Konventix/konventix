<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Konventix\Resources\Enums\SeatCompetitionStatus;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One competition of the event a seat's occupant plays in, for the
 * organiser's plan view (F3d, D-RES-05): the competition's and the team's
 * name and where the entry stands. From Resources' own read models
 * (`resource_competitions`, `resource_competition_entrants`), never
 * Competition's tables. Either name is null while the projection has not
 * heard it yet (before `competition:announce-competitions` /
 * `competition:announce-entrants` ran).
 */
#[TypeScript]
final class SeatCompetitionEntryData extends Data
{
    public function __construct(
        public readonly string $competitionId,
        public readonly ?string $competitionName,
        public readonly ?string $teamName,
        public readonly SeatCompetitionStatus $status,
    ) {}
}
