<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\Competition\Models\Stage;

/**
 * The soft check after a stage is saved (A2, #780, CONTRACT-04): a mode
 * whose veto needs a pool of at least best-of maps (`maps =
 * pool_at_least_best_of`) cannot set up a best-of-5 on a pool of three.
 * GameOps fails such a match at announce time; saying so when the stage is
 * saved lets the organizer fix the pool hours ahead. A warning, never a
 * refusal: the pool is the discipline's and may be filled in later.
 * Read outside the brand scope, like the rest of the save path.
 */
final class StageMapPoolWarning
{
    /** The same check for the competition a saved stage belongs to. */
    public static function forStage(Stage $stage): ?string
    {
        $competition = Competition::withoutGlobalScopes()->whereKey($stage->competition_id)->first();

        return $competition instanceof Competition ? self::forCompetition($competition) : null;
    }

    public static function forCompetition(Competition $competition): ?string
    {
        $discipline = Discipline::withoutGlobalScopes()->whereKey($competition->discipline_id)->first();

        if (! $discipline instanceof Discipline) {
            return null;
        }

        $capabilities = GameCatalogueEntry::capabilitiesFor($discipline->brand_id, $discipline->game_id, $discipline->game_mode);

        if (! $capabilities->needsMapPool()) {
            return null;
        }

        $bestOf = 1;

        foreach (Stage::withoutBrandScope()->where('competition_id', $competition->getKey())->get(['id', 'settings']) as $stage) {
            $bestOf = max($bestOf, (int) (($stage->settings ?? [])['best_of'] ?? 1));
        }

        $maps = count($discipline->map_pool ?? []);

        if ($maps >= $bestOf) {
            return null;
        }

        return __('Best of :bestOf needs at least :bestOf maps, and the discipline\'s map pool has :maps. Its matches cannot be set up on a game server until the pool is larger.', [
            'bestOf' => $bestOf,
            'maps' => $maps,
        ]);
    }
}
