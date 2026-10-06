<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Illuminate\Console\Command;
use Konventix\GameOps\Actions\AnnounceCatalogue;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * `game-ops:announce-catalogue` — the backfill of Competition's picker
 * (design §9.1). Safe to run any number of times.
 */
final class AnnounceCatalogueCommand extends Command
{
    protected $signature = 'game-ops:announce-catalogue {--brand= : Only this brand\'s games (ULID)}';

    protected $description = 'Re-emit GameCatalogued / GameRetired for every game so read models can be backfilled';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $brandId = $this->option('brand');

        $count = $dispatcher->as(Actor::system('game-ops:announce-catalogue'))->dispatch(
            AnnounceCatalogue::class,
            is_string($brandId) && $brandId !== '' ? $brandId : null,
        );

        $this->components->info("Announced {$count} game(s).");

        return self::SUCCESS;
    }
}
