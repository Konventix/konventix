<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Chat\Cs2LogSecret;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Servers\Rcon\Cs2Rcon;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Makes sure a fun server posts its log to Konventix (D-GOP-27, #760): the
 * HTTP log address with the server's secret is on the server (checked with
 * `logaddress_list_http`, added only when missing, so it is never doubled and
 * TMT2's or anybody else's address is never touched). A server restart drops
 * the address, which is why this runs on the switch, on a rotation and every
 * few minutes (`game-ops:assert-cs2-log-addresses`). Reached as
 * `game-ops:cs2-log` from `SyncCs2LogAddress`.
 *
 * `chat_log_registered_at` is when the address was last seen on the server;
 * it only moves forward on success, so the console shows how stale it is when
 * the server cannot be reached. Returns whether the address is on the server.
 * A server that is not a switched-on, enabled fun server with an RCON password
 * and a secret is left alone (`false`).
 */
final class AssertCs2LogAddress implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public static function capability(): BackedEnum
    {
        return Permission::OperateSessions;
    }

    public function handle(StaticServer $server): bool
    {
        if (! $server->is_fun_server
            || ! $server->is_enabled
            || ! $server->hasSecret('rcon_password')
            || $server->chat_log_secret === null) {
            return false;
        }

        $present = app(Cs2Rcon::class)->ensureLogAddress($server, Cs2LogSecret::url((string) $server->getKey(), $server->chat_log_secret));

        if ($present) {
            StaticServer::withoutBrandScope()->whereKey($server->getKey())->update(['chat_log_registered_at' => now()]);
        }

        return $present;
    }
}
