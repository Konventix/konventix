<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Competition\Data\DisciplineData;
use Konventix\Competition\Models\GameCatalogueEntry;

/**
 * A discipline's game mode must be a mode of its game as Competition's
 * catalogue knows it, and a mode needs maps for the veto to run over when
 * its capabilities say so (`maps = pool_at_least_best_of`, A2, #780; was
 * the engine string, #773). A game id without a mode is not checked: a
 * video-game discipline may exist before its GameOps game does (ADR-0062).
 */
trait GuardsDisciplineGame
{
    /**
     * Trimmed, empty entries dropped, first occurrence kept; null for none,
     * and always null without a game mode: a map pool belongs to a mode, so
     * one the form can no longer show must not stay stored. The same goes
     * for a mode whose capabilities ask for no maps (`maps = none`, #773,
     * #780): there is no veto to run over maps.
     *
     * @return list<string>|null
     */
    private function normalisedMapPool(string $brandId, DisciplineData $data): ?array
    {
        if ($data->gameMode === null || $data->mapPool === null) {
            return null;
        }

        $entry = $this->catalogueEntry($brandId, $data);

        if ($entry instanceof GameCatalogueEntry && ! $entry->capabilities($data->gameMode)->needsMapPool()) {
            return null;
        }

        $maps = [];

        foreach ($data->mapPool as $map) {
            $map = trim((string) $map);

            if ($map !== '' && ! in_array($map, $maps, true)) {
                $maps[] = $map;
            }
        }

        return $maps === [] ? null : $maps;
    }

    /**
     * @param  list<string>|null  $mapPool
     */
    private function guardGame(string $brandId, DisciplineData $data, ?array $mapPool): void
    {
        if ($data->gameMode === null) {
            return;
        }

        $entry = $this->catalogueEntry($brandId, $data);

        if (! in_array($data->gameMode, array_column($entry instanceof GameCatalogueEntry ? $entry->modes : [], 'key'), true)) {
            throw ValidationException::withMessages([
                'gameMode' => __('Pick a mode of the chosen game.'),
            ]);
        }

        if ($mapPool === null && $entry instanceof GameCatalogueEntry && $entry->capabilities($data->gameMode)->needsMapPool()) {
            throw ValidationException::withMessages([
                'mapPool' => __('A game mode needs a map pool.'),
            ]);
        }
    }

    private function catalogueEntry(string $brandId, DisciplineData $data): ?GameCatalogueEntry
    {
        return $data->gameId === null ? null : GameCatalogueEntry::withoutBrandScope()
            ->forBrand($brandId)
            ->where('game_id', $data->gameId)
            ->first();
    }
}
