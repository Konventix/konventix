<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Hides one line of a Minecraft server's chat in the console (#760), the
 * moderation the match rooms have: the line stays in the list as "hidden"
 * and shows no text. It only affects the console's copy; the competition
 * room's copy is a Community message and is moderated there (`admin.rooms`).
 * Idempotent. Audited as `game-ops.server-chat-line-hidden` with the line's
 * id, never its text.
 */
final class HideMinecraftChatLine implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(MinecraftChatLine $line): MinecraftChatLine
    {
        if ($line->hidden_at !== null) {
            return $line;
        }

        $line->forceFill(['hidden_at' => now()])->save();

        AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.server-chat-line-hidden', (string) $line->static_server_id, (string) $line->brand_id, [
            'line_id' => (string) $line->getKey(),
        ]));

        return $line;
    }
}
