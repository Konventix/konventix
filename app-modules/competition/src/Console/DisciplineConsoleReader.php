<?php

declare(strict_types=1);

namespace Konventix\Competition\Console;

use Konventix\Competition\Data\GameCatalogueOptionData;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;

/**
 * What the discipline console shows beside disciplines `DisciplinesAdminQuery`
 * has already proven (ADR-0015 step 4, R27): how many competitions run each,
 * and the game picker (ADR-0062). Brand explicit (ADR-0029).
 */
final class DisciplineConsoleReader
{
    /**
     * A grouped count rather than `withCount()`: the latter re-applies
     * BrandScope on the counted model and reads zero on this host.
     *
     * @param  list<string>  $disciplineIds
     * @return array<string, int>
     */
    public function competitionCounts(array $disciplineIds): array
    {
        return Competition::withoutBrandScope()
            ->selectRaw('discipline_id, count(*) as aggregate')
            ->whereIn('discipline_id', $disciplineIds)
            ->groupBy('discipline_id')
            ->pluck('aggregate', 'discipline_id')
            ->map(fn (mixed $count): int => (int) $count)
            ->all();
    }

    /**
     * This brand's live games from GameOps' catalogue, plus the discipline's
     * own game if it was retired since, so the form never silently drops it.
     *
     * @return list<GameCatalogueOptionData>
     */
    public function catalogue(Discipline $discipline): array
    {
        return array_values(GameCatalogueEntry::withoutBrandScope()
            ->forBrand($discipline->brand_id)
            ->where(fn ($query) => $query
                ->whereNull('retired_at')
                ->when($discipline->game_id !== null, fn ($inner) => $inner->orWhere('game_id', $discipline->game_id)))
            ->orderBy('name')
            ->get()
            ->map(static fn (GameCatalogueEntry $entry): GameCatalogueOptionData => GameCatalogueOptionData::ofEntry($entry))
            ->all());
    }

    /** Why the team-size field may be frozen: `UpdateDiscipline` refuses the change either way. */
    public function competitionsUsing(Discipline $discipline): int
    {
        return Competition::withoutBrandScope()
            ->where('brand_id', $discipline->brand_id)
            ->where('discipline_id', $discipline->getKey())
            ->count();
    }
}
