<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Chat\MinecraftChatText;
use Konventix\GameOps\Chat\MinecraftRelayBudget;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Jobs\RelayMinecraftChatLine;
use Konventix\GameOps\Models\MinecraftChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * The desk's answer in a Minecraft server's chat view (D-GOP-21, #760): said
 * in that one server over RCON as `[Konventix] [Orga] <text>` and kept in the
 * view as an `out` line. The operator's name never leaves Konventix: the
 * players see "Orga". It goes to this server only, not to the competition's
 * room or the other servers (a room line goes through the room). Sanitised
 * like every line; over the same per-server budget as a room line, so a
 * mashed Enter is refused, not queued. The kept line and the queued job
 * share a key, so a retry of the request cannot say it twice.
 *
 * @return MinecraftChatLine the kept line
 */
final class ReplyInMinecraftChat implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public const string LABEL = 'Orga';

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(StaticServer $server, string $text): MinecraftChatLine
    {
        if ($server->kind !== ServerKind::MinecraftJava || ! $server->is_enabled || ! $server->hasSecret('rcon_password') || $server->rcon_port === null) {
            throw ValidationException::withMessages([
                'text' => __('This server cannot be reached by RCON: check that it is enabled and that its RCON port and password are set.'),
            ]);
        }

        $clean = MinecraftChatText::line($text);
        $line = $clean === null ? null : MinecraftChatText::tellraw('[Orga]', $clean);

        if ($clean === null || $line === null) {
            throw ValidationException::withMessages(['text' => __('Write something to say.')]);
        }

        if (! MinecraftRelayBudget::allow((string) $server->getKey())) {
            throw ValidationException::withMessages(['text' => __('Slow down: wait a moment before the next line.')]);
        }

        $kept = DB::transaction(function () use ($server, $clean): MinecraftChatLine {
            $row = new MinecraftChatLine;
            $row->forceFill([
                'brand_id' => $server->brand_id,
                'static_server_id' => $server->getKey(),
                'direction' => MinecraftChatLine::OUT,
                'said_at' => now(),
                'player_name' => self::LABEL,
                'text' => $clean,
            ])->save();

            return $row;
        });

        RelayMinecraftChatLine::dispatch((string) $server->getKey(), (string) $kept->getKey(), $line)->afterCommit();

        return $kept;
    }
}
