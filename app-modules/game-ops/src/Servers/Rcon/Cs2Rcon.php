<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers\Rcon;

use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Models\StaticServer;
use Konventix\GameOps\Status\ProbeAddress;

/**
 * What Konventix says to a catalogue CS2 server over RCON (D-GOP-27, #760).
 * CS2's RCON is Source RCON on the game port (TCP), with the RCON password of
 * the server's settings; an `rcon_port`, when one is stored, wins.
 *
 * Two things only, and nothing that touches a match: `say <line>` (changes no
 * state, so it is safe while TMT2 runs a match on the server) and Konventix's
 * own HTTP log address (`logaddress_list_http`, `logaddress_add_http`,
 * `logaddress_del_http`). The address is only ever added when `list` does not
 * show it and only ever removed by its exact URL: `logaddress_delall_http`
 * would take TMT2's away too and is never sent.
 *
 * The host is typed by a brand's staff, so it goes through the status probe's
 * guard (`ProbeAddress`, `GAME_OPS_STATUS_ALLOW_CIDRS`) and the connection is
 * made to the address it resolved to: a catalogue entry cannot aim Konventix's
 * RCON at the cluster's own network. A host the guard refuses is `false`
 * without a call, like a missing port or password. Nothing here logs a
 * command or a password: a command carries somebody's words or the log
 * address's secret.
 */
final class Cs2Rcon
{
    public function __construct(private readonly RconClient $client) {}

    /**
     * @return bool whether the server took the line
     */
    public function say(StaticServer $server, string $line): bool
    {
        return $this->run($server, 'say '.$line) !== null;
    }

    /**
     * Makes sure the server posts its log to `$url`: adds it when
     * `logaddress_list_http` does not show it (a restart drops it), turns
     * logging on, and leaves every other address alone.
     *
     * @return bool whether the address is on the server afterwards
     */
    public function ensureLogAddress(StaticServer $server, string $url): bool
    {
        $listed = $this->run($server, 'logaddress_list_http');

        if ($listed === null || ! self::safeUrl($url)) {
            return false;
        }

        if (str_contains($listed, $url)) {
            return true;
        }

        return $this->run($server, 'log on') !== null && $this->run($server, 'logaddress_add_http "'.$url.'"') !== null;
    }

    /**
     * Removes `$url`, and only it, when the server lists it.
     *
     * @return bool whether the address is off the server afterwards
     */
    public function removeLogAddress(StaticServer $server, string $url): bool
    {
        $listed = $this->run($server, 'logaddress_list_http');

        if ($listed === null || ! self::safeUrl($url)) {
            return false;
        }

        if (! str_contains($listed, $url)) {
            return true;
        }

        return $this->run($server, 'logaddress_del_http "'.$url.'"') !== null;
    }

    /** The answer, or null when the call could not be made or failed. */
    private function run(StaticServer $server, string $command): ?string
    {
        $password = $server->secret('rcon_password');

        if ($server->kind !== ServerKind::Cs2 || $password === null) {
            return null;
        }

        $address = ProbeAddress::resolve($server->host);

        if ($address === null) {
            return null;
        }

        try {
            return $this->client->run($address, $server->rcon_port ?? $server->port, $password, $command);
        } catch (RconFailed) {
            return null;
        }
    }

    /** A URL that can sit inside the command's quotes: nothing that ends them. */
    private static function safeUrl(string $url): bool
    {
        return preg_match('#^https?://[A-Za-z0-9.:\[\]_/-]+$#', $url) === 1;
    }
}
