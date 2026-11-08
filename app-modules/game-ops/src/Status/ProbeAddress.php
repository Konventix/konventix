<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Illuminate\Support\Facades\Cache;

/**
 * Turns a catalogue host into the address a probe connects to, and refuses
 * the ones probes must never reach. A static server's host is typed by a
 * brand's staff, and the probe runs inside the cluster: without this a
 * catalogue entry could scan the cluster's own network or its metadata
 * address through the "online" flag. Loopback, link-local, private and other
 * reserved ranges are refused unless `game-ops.status.allow_private` is on
 * (tests, an operator probing a venue network it can reach).
 *
 * Name resolution is the one blocking call left in a round, so it is cached,
 * a failure for a minute too: a dead name costs one wait, not one per round.
 * IPv4 only, like the game protocols' usual deployments.
 */
final class ProbeAddress
{
    private const int FOUND_SECONDS = 300;

    private const int MISSING_SECONDS = 60;

    /** The address to connect to, or null when the host does not resolve or may not be probed. */
    public static function resolve(string $host): ?string
    {
        $host = trim($host, "[] \t");

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : self::lookup($host);

        if ($ip === null) {
            return null;
        }

        if (! (bool) config('game-ops.status.allow_private', false)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return null;
        }

        return $ip;
    }

    private static function lookup(string $host): ?string
    {
        $key = 'game-ops:status:dns:'.strtolower($host);
        $cached = Cache::get($key);

        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }

        $ip = gethostbyname($host);
        $found = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $ip !== $host;

        Cache::put($key, $found ? $ip : '', $found ? self::FOUND_SECONDS : self::MISSING_SECONDS);

        return $found ? $ip : null;
    }
}
