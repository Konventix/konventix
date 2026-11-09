<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Forgets the console's copy of Minecraft chat older than
 * `game-ops.minecraft_chat.retention_days` (30, D-GOP-21, #760): somebody's
 * words are not kept for longer than a LAN's aftermath needs. Run daily by
 * the schedule, like `PruneWebhookReceipts` by the resync. The competition
 * room's copy follows Community's own retention.
 */
final class PruneMinecraftChatLines implements AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(): int
    {
        $cutoff = CarbonImmutable::now()->subDays((int) config('game-ops.minecraft_chat.retention_days', 30));

        return MinecraftChatLine::withoutBrandScope()->where('said_at', '<', $cutoff)->delete();
    }
}
