<?php

declare(strict_types=1);

namespace Konventix\GameOps\Catalogue;

use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;
use Konventix\GameOps\Models\Game;
use Konventix\GameOps\Models\GameMode;

/**
 * The one place a game becomes its contract event, so a save, a retirement
 * and the backfill can never describe the same game two ways. Modes are read
 * outside the brand scope: the save runs on the admin host and the backfill
 * from the command line, where the scope hardens or has no brand.
 *
 * Every mode carries its capabilities from the engine definition (A2,
 * #780), so the backfill (`game-ops:announce-catalogue`) is also how a
 * projection written before them catches up.
 */
final class CatalogueAnnouncement
{
    public static function of(Game $game): GameCatalogued|GameRetired
    {
        if (! $game->is_active) {
            return new GameRetired(gameId: (string) $game->getKey(), brandId: $game->brand_id);
        }

        $definition = $game->engine->definition();

        $modes = array_values(GameMode::withoutBrandScope()
            ->where('game_id', $game->getKey())
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (GameMode $mode): array => [
                'key' => $mode->key,
                'name' => $mode->name,
                'teamSize' => $mode->team_size,
                'capabilities' => $definition->capabilities($mode),
            ])
            ->all());

        return new GameCatalogued(
            gameId: (string) $game->getKey(),
            brandId: $game->brand_id,
            name: $game->name,
            slug: $game->slug,
            iconMediaId: $game->icon_media_id,
            engine: $game->engine->value,
            modes: $modes,
        );
    }
}
