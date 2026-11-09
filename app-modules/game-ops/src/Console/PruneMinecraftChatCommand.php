<?php

declare(strict_types=1);

namespace Konventix\GameOps\Console;

use Illuminate\Console\Command;
use Konventix\GameOps\Actions\PruneMinecraftChatLines;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Prunes the console's copy of Minecraft chat past its retention (#760),
 * daily. Not per brand: the lines are brand-scoped rows, the cutoff is not.
 */
final class PruneMinecraftChatCommand extends Command
{
    protected $signature = 'game-ops:prune-minecraft-chat';

    protected $description = 'Delete Minecraft chat lines older than the retention window.';

    public function handle(ActionDispatcher $dispatcher): int
    {
        $count = $dispatcher->as(Actor::system('game-ops:prune-minecraft-chat'))->dispatch(PruneMinecraftChatLines::class);

        $this->info("Pruned {$count} Minecraft chat lines.");

        return self::SUCCESS;
    }
}
