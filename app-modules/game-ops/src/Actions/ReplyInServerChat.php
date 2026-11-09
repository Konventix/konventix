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
use Konventix\GameOps\Jobs\RelayServerChatLine;
use Konventix\GameOps\Models\ServerChatLine;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Status\ProbeAddress;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * The desk's answer in a catalogue server's chat view (D-GOP-21, D-GOP-27,
 * #760): said in that one server over RCON, on Minecraft as `tellraw @a` and
 * on CS2 as `say` (also while a match runs on the server: `say` changes no
 * match state, TMT2 keeps control), as `[Konventix] [Orga]: <text>`, and kept
 * in the view as an `out` line. The operator's name never leaves Konventix: the
 * players see "Orga". It goes to this server only, not to the competition's
 * room or the other servers (a room line goes through the room). Sanitised
 * like every line; over the same per-server budget as a room line, so a
 * mashed Enter is refused, not queued. The kept line and the queued job
 * share a key, so a retry of the request cannot say it twice.
 *
 * @return ServerChatLine the kept line
 */
final class ReplyInServerChat implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AuthorizesBrandRows;

    public const string LABEL = 'Orga';

    public static function capability(): BackedEnum
    {
        return Permission::ManageServers;
    }

    public function handle(StaticServer $server, string $text): ServerChatLine
    {
        $minecraft = $server->kind === ServerKind::MinecraftJava;

        if (! $server->is_enabled || ! $server->hasSecret('rcon_password') || ($minecraft && $server->rcon_port === null)) {
            throw ValidationException::withMessages([
                'text' => __('This server cannot be reached by RCON: check that it is enabled and that its RCON port and password are set.'),
            ]);
        }

        if (! $minecraft && ProbeAddress::resolve($server->host) === null) {
            throw ValidationException::withMessages([
                'text' => __('Konventix may not reach this server\'s address over RCON.'),
            ]);
        }

        $clean = MinecraftChatText::line($text);
        $line = $clean === null ? null : ($minecraft
            ? MinecraftChatText::tellraw('[Orga]', $clean)
            : MinecraftChatText::say('[Orga]', $clean));

        if ($clean === null || $line === null) {
            throw ValidationException::withMessages(['text' => __('Write something to say.')]);
        }

        if (! MinecraftRelayBudget::allow((string) $server->getKey())) {
            throw ValidationException::withMessages(['text' => __('Slow down: wait a moment before the next line.')]);
        }

        $kept = DB::transaction(function () use ($server, $clean): ServerChatLine {
            $row = new ServerChatLine;
            $row->forceFill([
                'brand_id' => $server->brand_id,
                'static_server_id' => $server->getKey(),
                'direction' => ServerChatLine::OUT,
                'said_at' => now(),
                'player_name' => self::LABEL,
                'text' => $clean,
            ])->save();

            return $row;
        });

        RelayServerChatLine::dispatch((string) $server->getKey(), (string) $kept->getKey(), $line)->afterCommit();

        return $kept;
    }
}
