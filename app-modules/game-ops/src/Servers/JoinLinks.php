<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

use Konventix\GameOps\Data\ServerJoinData;
use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;

/**
 * How a person joins a server (#760, D-GOP-19), always built here on the
 * server, never in the browser: the join password is only ever put into a
 * link for somebody the caller has already judged allowed to have it.
 *
 *  - CS2: `steam://connect/<host>:<port>/<password>` (no password segment
 *    when the server has none) and the spectator link
 *    `steam://connect/<host>:<tv_port>`;
 *  - Minecraft Java: the address `<host>:<port>` to copy, no deep link.
 *
 * Holds no state and reads no secret of its own: the caller passes the
 * password it may reveal.
 */
final class JoinLinks
{
    /**
     * A catalogue server's join data. `$revealPassword` is the caller's
     * decision (a live ticket for the server's event); without it the CS2
     * link carries no password and `password` is null.
     */
    public static function forStatic(StaticServer $server, bool $revealPassword): ServerJoinData
    {
        if ($server->kind === ServerKind::MinecraftJava) {
            return new ServerJoinData(address: self::address($server->host, $server->port), connectUrl: null, tvUrl: null, password: null);
        }

        $password = $revealPassword ? $server->secret('server_password') : null;

        return new ServerJoinData(
            address: self::address($server->host, $server->port),
            connectUrl: self::steam($server->host, $server->port, $password),
            tvUrl: $server->tv_port === null ? null : self::steam($server->host, $server->tv_port),
            password: $password,
        );
    }

    public static function address(string $host, int $port): string
    {
        return $host.':'.$port;
    }

    /**
     * `steam://connect/host:port[/password]`; the password is percent-encoded
     * so a slash or a space in it cannot break out of the path segment.
     */
    public static function steam(string $host, int $port, ?string $password = null): string
    {
        $link = 'steam://connect/'.self::address($host, $port);

        return $password === null || $password === '' ? $link : $link.'/'.rawurlencode($password);
    }
}
