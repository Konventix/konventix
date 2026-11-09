<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Turns a catalogue host into the address a probe connects to, and refuses
 * the ones probes must never reach. A static server's host is typed by a
 * brand's staff and the probe runs inside the cluster: without this a
 * catalogue entry could scan the cluster's own network through the "online"
 * flag.
 *
 * The rule, on every address the host resolves to:
 *  - loopback, link-local (169.254.0.0/16 with the metadata address, fe80::/10)
 *    and unspecified addresses are refused always, even inside a listed CIDR;
 *  - an address inside a CIDR of `game-ops.status.allow_cidrs`
 *    (`GAME_OPS_STATUS_ALLOW_CIDRS`, comma-separated, IPv4 and IPv6, e.g.
 *    `10.20.0.0/16`) is allowed even when it is private or reserved: a LAN's
 *    servers sit on private addresses (D-GOP-20);
 *  - any other private or reserved address is refused; public ones pass.
 * A name that resolves to several addresses is probed only if ALL of them are
 * allowed, so a DNS answer mixing a server with a cluster address cannot
 * steer a probe there. `game-ops.status.allow_private` switches the guard off
 * for the test suite's loopback fake servers; no config file, env variable or
 * chart sets it.
 *
 * Name resolution is the one blocking call left in a round, so it is cached
 * (five minutes, a failure one minute): a dead name costs one wait, not one
 * per round.
 */
final class ProbeAddress
{
    private const int FOUND_SECONDS = 300;

    private const int MISSING_SECONDS = 60;

    /** The address to connect to, or null when the host does not resolve or any of its addresses may not be probed. */
    public static function resolve(string $host): ?string
    {
        $host = trim($host, "[] \t");

        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        $ips = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : self::lookup($host);

        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! self::allowed($ip)) {
                return null;
            }
        }

        return $ips[0];
    }

    public static function allowed(string $ip): bool
    {
        if ((bool) config('game-ops.status.allow_private', false)) {
            return true;
        }

        $packed = self::pack($ip);

        if ($packed === null) {
            return false;
        }

        if (self::alwaysRefused($packed)) {
            return false;
        }

        $candidate = self::v4Of($packed) ?? $packed;

        foreach (self::cidrs() as [$network, $bits]) {
            if (strlen($network) === strlen($candidate) && self::within($candidate, $network, $bits)) {
                return true;
            }
        }

        return filter_var(self::unmap($packed), FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * The configured CIDRs as [packed network, prefix bits]; invalid entries
     * are skipped (`warnAboutInvalid()` says so once at boot).
     *
     * @return list<array{0: string, 1: int}>
     */
    public static function cidrs(): array
    {
        $parsed = [];

        foreach (self::entries() as $entry) {
            $cidr = self::parseCidr($entry);

            if ($cidr !== null) {
                $parsed[] = $cidr;
            }
        }

        return $parsed;
    }

    /** One warning for the entries that are no CIDR; never a crash. */
    public static function warnAboutInvalid(): void
    {
        $invalid = array_values(array_filter(self::entries(), static fn (string $entry): bool => self::parseCidr($entry) === null));

        if ($invalid !== []) {
            Log::warning('GAME_OPS_STATUS_ALLOW_CIDRS holds entries that are no CIDR and are ignored: '.implode(', ', $invalid));
        }
    }

    /** @return list<string> */
    private static function entries(): array
    {
        $raw = config('game-ops.status.allow_cidrs', '');
        $list = is_array($raw) ? $raw : explode(',', (string) $raw);

        return array_values(array_filter(array_map(static fn (mixed $entry): string => trim((string) $entry), $list), static fn (string $entry): bool => $entry !== ''));
    }

    /** @return array{0: string, 1: int}|null */
    private static function parseCidr(string $entry): ?array
    {
        $parts = explode('/', $entry);

        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return null;
        }

        $network = self::pack($parts[0]);
        $bits = (int) $parts[1];

        if ($network === null || $bits > strlen($network) * 8) {
            return null;
        }

        return [$network, $bits];
    }

    private static function pack(string $ip): ?string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP) === false ? false : inet_pton($ip);

        return $packed === false ? null : $packed;
    }

    /** An IPv4-mapped IPv6 address (::ffff:a.b.c.d) as the IPv4 it stands for, as text. */
    private static function unmap(string $packed): string
    {
        $v4 = self::v4Of($packed);

        return (string) inet_ntop($v4 ?? $packed);
    }

    private static function v4Of(string $packed): ?string
    {
        return strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xFF\xFF") ? substr($packed, 12) : null;
    }

    private static function alwaysRefused(string $packed): bool
    {
        $packed = self::v4Of($packed) ?? $packed;

        if (strlen($packed) === 4) {
            return self::within($packed, "\x7F\0\0\0", 8)
                || self::within($packed, "\xA9\xFE\0\0", 16)
                || self::within($packed, "\0\0\0\0", 8);
        }

        return $packed === str_repeat("\0", 16)
            || $packed === str_repeat("\0", 15)."\x01"
            || self::within($packed, "\xFE\x80".str_repeat("\0", 14), 10);
    }

    private static function within(string $packed, string $network, int $bits): bool
    {
        $whole = intdiv($bits, 8);

        if (substr($packed, 0, $whole) !== substr($network, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($packed[$whole]) & $mask) === (ord($network[$whole]) & $mask);
    }

    /** @return list<string> */
    private static function lookup(string $host): array
    {
        $key = 'game-ops:status:dns:'.strtolower($host);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return array_values(array_filter($cached, is_string(...)));
        }

        $ips = gethostbynamel($host) ?: [];

        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $ips[] = $record['ipv6'];
            }
        }

        Cache::put($key, $ips, $ips === [] ? self::MISSING_SECONDS : self::FOUND_SECONDS);

        return $ips;
    }
}
