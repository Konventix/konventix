<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Chat\MinecraftChatToken;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Generates a Minecraft server's chat token, or rotates it (D-GOP-21, #760):
 * the plugin's bearer credential for the chat webhook. The new token is the
 * return value and is shown once; only its SHA-256 is stored, so nothing can
 * show it again and the token API has no endpoint for it. Rotating replaces
 * the hash, so the old token stops working at once. Audited as
 * `game-ops.server-chat-token-rotated` (name only, never the token).
 * Database only, so a dry run is honest.
 */
final class RotateMinecraftChatToken implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(StaticServer $server): string
    {
        return DB::transaction(function () use ($server): string {
            /** @var StaticServer $row */
            $row = StaticServer::withoutBrandScope()->lockForUpdate()->findOrFail($server->getKey());

            if ($row->kind !== ServerKind::MinecraftJava) {
                throw ValidationException::withMessages([
                    'server' => __('Only a Minecraft server has a chat token.'),
                ]);
            }

            [$token, $hash] = MinecraftChatToken::issue();

            $had = $row->chat_token_hash !== null;
            $row->forceFill(['chat_token_hash' => $hash, 'chat_token_rotated_at' => now()])->save();

            AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.server-chat-token-rotated', (string) $row->getKey(), (string) $row->brand_id, [
                'name' => $row->name,
                'replaced' => $had,
            ]));

            return $token;
        });
    }
}
