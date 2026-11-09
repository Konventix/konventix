<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\Rcon\Cs2Rcon;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Says one already-sanitised line in a catalogue CS2 server over RCON as `say`
 * (D-GOP-27, #760), the counterpart of `SayInMinecraft`. Reached from
 * `RelayServerChatLine` as `game-ops:chat-relay`. It is not `SayInMatch`: that
 * goes through TMT2 and needs a match; this is Konventix's own RCON call, so it
 * works outside matches and, because `say` changes no match state, while one
 * runs. Changes nothing on the server's row. `Unsupported` is a server that
 * cannot be reached by RCON at all (disabled, not CS2, no password stored).
 */
final class SayInCs2 implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(StaticServer $server, string $line): SayOutcome
    {
        if ($server->kind !== ServerKind::Cs2 || ! $server->is_enabled || ! $server->hasSecret('rcon_password')) {
            return SayOutcome::Unsupported;
        }

        return app(Cs2Rcon::class)->say($server, $line) ? SayOutcome::Sent : SayOutcome::Failed;
    }
}
