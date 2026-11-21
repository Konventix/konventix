<?php

declare(strict_types=1);

namespace Konventix\Competition\Support;

use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Whether GameOps runs servers for a competition's matches: the module is on
 * for the brand, and the discipline is announced to GameOps with a game and
 * mode (`ScheduleMatch`) whose capabilities in Competition's catalogue say
 * `automated` (D-GOP-28: `manual` gets no session; D-GOP-30: the capability is
 * the only gate, the discipline's kind is a label). A match has no mode of its
 * own, so the discipline's mode is the one asked; a retired game runs nothing.
 *
 * The one rule for the desk's GameOps badge and hint (`TournamentDesk`) and for
 * `StartMatch`, which times such a match instead of starting it while it has no
 * time (#816): the two must not disagree about which matches a server starts.
 */
final class GameServerMatches
{
    public static function runOnServers(Competition $competition): bool
    {
        if (! app(ModuleGate::class)->isActiveForBrand('game-ops', (string) $competition->brand_id)) {
            return false;
        }

        $discipline = Discipline::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->whereKey($competition->discipline_id)
            ->first();

        if (! $discipline instanceof Discipline || $discipline->game_id === null || $discipline->game_mode === null) {
            return false;
        }

        $entry = GameCatalogueEntry::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('game_id', $discipline->game_id)
            ->whereNull('retired_at')
            ->first();

        return $entry instanceof GameCatalogueEntry && $entry->capabilities($discipline->game_mode)->automated;
    }
}
