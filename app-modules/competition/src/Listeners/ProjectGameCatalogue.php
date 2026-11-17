<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Illuminate\Support\Str;
use Konventix\Competition\Models\GameCatalogueEntry;
use Konventix\GameOps\Events\GameCatalogued;
use Konventix\GameOps\Events\GameRetired;

/**
 * Keeps `competition_game_catalogue` current (ADR-0062, GameOps design
 * §9.1). The `Konventix\GameOps\Events\` imports are the sanctioned
 * exception: events are the public contract, and `GameOpsBoundaryTest`
 * allows nothing else of GameOps here.
 *
 * Every write is an upsert keyed on `game_id`, so a re-announcement, a
 * replayed backfill or two workers at once leave one row holding the newest
 * statement. Ungated, like every projection in this module: a brand that
 * switches tournaments on finds its games already there.
 *
 * The modes are stored as announced, each with its `capabilities` (A2,
 * #780), which `GameCatalogueEntry::capabilities()` reads.
 */
final class ProjectGameCatalogue
{
    public function handleCatalogued(GameCatalogued $event): void
    {
        GameCatalogueEntry::withoutBrandScope()->upsert(
            [[
                'id' => (string) Str::ulid(),
                'brand_id' => $event->brandId,
                'game_id' => $event->gameId,
                'name' => $event->name,
                'slug' => $event->slug,
                'icon_media_id' => $event->iconMediaId,
                'engine' => $event->engine,
                'modes' => json_encode($event->modes, JSON_THROW_ON_ERROR),
                'retired_at' => null,
            ]],
            ['game_id'],
            ['brand_id', 'name', 'slug', 'icon_media_id', 'engine', 'modes', 'retired_at'],
        );
    }

    /**
     * A retirement of a game this projection never heard of says nothing it
     * could store: the event carries no name.
     */
    public function handleRetired(GameRetired $event): void
    {
        GameCatalogueEntry::withoutBrandScope()
            ->where('game_id', $event->gameId)
            ->whereNull('retired_at')
            ->update(['retired_at' => now()]);
    }
}
