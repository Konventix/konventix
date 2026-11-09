<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\Rcon\Cs2Rcon;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Takes Konventix's own HTTP log address off a server (D-GOP-27, #760), when
 * the switch goes off or the secret is rotated: `$url` is the exact address
 * that was registered, nothing else is removed (never `delall`). Reached as
 * `game-ops:cs2-log` from `SyncCs2LogAddress`. Returns whether the address is
 * gone; a server that cannot be reached keeps it, which is harmless: with the
 * switch off the webhook answers 404.
 */
final class RemoveCs2LogAddress implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(StaticServer $server, string $url): bool
    {
        return app(Cs2Rcon::class)->removeLogAddress($server, $url);
    }
}
