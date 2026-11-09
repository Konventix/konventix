<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\Rcon\MinecraftRcon;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Says one already-sanitised line in a Minecraft server over RCON (D-GOP-21,
 * #760), the counterpart of `SayInMatch`. Reached from
 * `RelayMinecraftChatLine` as `game-ops:chat-relay`. Changes nothing on the
 * server's row: a relay that fails is a lost chat line, never a reason to
 * touch the catalogue. `Unsupported` is a server that cannot be reached by
 * RCON at all (disabled, not Minecraft, no port or password stored).
 */
final class SayInMinecraft implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(StaticServer $server, string $line): SayOutcome
    {
        if (! $server->is_enabled || ! $server->hasSecret('rcon_password') || $server->rcon_port === null) {
            return SayOutcome::Unsupported;
        }

        return app(MinecraftRcon::class)->say($server, $line) ? SayOutcome::Sent : SayOutcome::Failed;
    }
}
