<?php

declare(strict_types=1);

namespace Konventix\Competition\Api;

use Konventix\Competition\Data\CompetitionApiData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Models\Stage;

/**
 * The token API's competition rows (`CompetitionApiData`) for competitions a
 * finder Query has already proven (ADR-0015 step 4): the first stage and the
 * number of entrants holding a slot, one grouped query each for a page, brand
 * explicit and never through the ambient scope (ADR-0029).
 */
final class CompetitionAssembler
{
    /**
     * @param  iterable<Competition>  $competitions
     * @return list<CompetitionApiData>
     */
    public function rows(iterable $competitions): array
    {
        $competitions = collect($competitions)->values();

        if ($competitions->isEmpty()) {
            return [];
        }

        $ids = $competitions->map(fn (Competition $competition): string => (string) $competition->getKey())->all();

        /** @var array<string, Stage> $stages */
        $stages = Stage::withoutBrandScope()
            ->whereIn('competition_id', $ids)
            ->orderBy('sequence')
            ->get()
            ->unique('competition_id')
            ->keyBy('competition_id')
            ->all();

        $counts = Entrant::withoutBrandScope()
            ->selectRaw('competition_id, count(*) as aggregate')
            ->whereIn('competition_id', $ids)
            ->whereIn('state', Entrant::slotHoldingStates())
            ->groupBy('competition_id')
            ->pluck('aggregate', 'competition_id');

        return array_values($competitions
            ->map(fn (Competition $competition): CompetitionApiData => CompetitionApiData::ofCompetition(
                $competition,
                $stages[$competition->getKey()] ?? null,
                (int) ($counts[$competition->getKey()] ?? 0),
            ))
            ->all());
    }

    public function one(Competition $competition): CompetitionApiData
    {
        return $this->rows([$competition->refresh()])[0];
    }
}
