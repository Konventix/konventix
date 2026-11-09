<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Chat\Cs2LogSecret;
use Konventix\GameOps\Chat\MinecraftChatToken;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Events\GameOpsActionRecorded;
use Konventix\GameOps\Jobs\SyncCs2LogAddress;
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
 *
 * A fun CS2 server (D-GOP-27) has the same control for the secret in its log
 * address: rotating issues a new one, stores its hash and the encrypted secret
 * Konventix needs to register it, and queues `SyncCs2LogAddress`, which takes
 * the old address off the server and puts the new one on. Nobody is shown
 * that secret (Konventix is the only party that ever needs it), so the answer
 * is null. A server that is not switched to fun server has none to rotate.
 */
final class RotateServerChatToken implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(StaticServer $server): ?string
    {
        return DB::transaction(function () use ($server): ?string {
            /** @var StaticServer $row */
            $row = StaticServer::withoutBrandScope()->lockForUpdate()->findOrFail($server->getKey());

            if ($row->kind === ServerKind::Cs2 && $row->is_fun_server) {
                return $this->rotateLogSecret($row);
            }

            if ($row->kind !== ServerKind::MinecraftJava) {
                throw ValidationException::withMessages([
                    'server' => __('Only a Minecraft server or a CS2 fun server has a chat token.'),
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

    private function rotateLogSecret(StaticServer $row): null
    {
        $old = $row->chat_log_secret === null ? null : Cs2LogSecret::url((string) $row->getKey(), $row->chat_log_secret);

        [$secret, $hash] = Cs2LogSecret::issue();

        $row->forceFill([
            'chat_log_secret' => $secret,
            'chat_token_hash' => $hash,
            'chat_token_rotated_at' => now(),
            'chat_log_registered_at' => null,
        ])->save();

        SyncCs2LogAddress::dispatch((string) $row->getKey(), $old)->afterCommit();

        AfterCommit::dispatch(new GameOpsActionRecorded('game-ops.server-chat-token-rotated', (string) $row->getKey(), (string) $row->brand_id, [
            'name' => $row->name,
            'replaced' => $old !== null,
        ]));

        return null;
    }
}
