<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

/**
 * The key the waiting room's network ceiling counts under (#367).
 * `IssueWaitingRoomTicket` charges "the network" of a request, and this is
 * what names that network, in two steps.
 *
 * **The bucket.** An IPv4 address is its own bucket. An IPv6 address is
 * counted by its /64: a subscriber is handed a whole /64 (2^64 addresses),
 * so counting per address, as an IPv4 ceiling would, left the ceiling
 * meaningless for them — one line, practically unlimited addresses. An
 * IPv4-mapped IPv6 address (`::ffff:203.0.113.7`, which a dual-stack
 * socket reports for an IPv4 peer) is the IPv4 address it wraps, so one
 * visitor does not get two counters by arriving over either spelling. A
 * zone suffix (`fe80::1%eth0`) is dropped, and an address PHP cannot parse
 * is kept as its own lower-cased text (a missing address is the empty one),
 * so the ceiling still counts it rather than failing a request over it.
 *
 * **The key.** `hash_hmac('sha256', 'network:'.brandId.':'.bucket,
 * app.key)`, in its own signing domain like {@see ClientCookie}. A plain
 * SHA-256 of an IPv4 address has 2^32 inputs and is reversed by trying them
 * all in minutes, which matters the day a counter key reaches a log, a
 * Redis dump or an export; without `app.key` the key tells nothing about
 * the address it counts. The brand is part of the input, so one network has
 * unrelated keys on two brands and the two cannot be linked by them.
 */
final class NetworkKey
{
    private const IPV6_PREFIX_BYTES = 8;

    public static function of(string $brandId, ?string $ip): string
    {
        return hash_hmac('sha256', 'network:'.$brandId.':'.self::bucket($ip), (string) config('app.key'));
    }

    /**
     * The address the ceiling counts: the IPv4 address itself, or the /64
     * of an IPv6 address written as its first 64 bits in hex plus `/64`.
     */
    public static function bucket(?string $ip): string
    {
        $text = trim($ip ?? '');
        $withoutZone = explode('%', $text, 2)[0];
        $packed = $withoutZone === '' ? false : @inet_pton($withoutZone);

        if (! is_string($packed)) {
            return 'raw:'.strtolower($text);
        }

        if (strlen($packed) === 4) {
            return (string) inet_ntop($packed);
        }

        // ::ffff:a.b.c.d — ten zero bytes, 0xffff, then the IPv4 address.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return bin2hex(substr($packed, 0, self::IPV6_PREFIX_BYTES)).'/64';
    }
}
