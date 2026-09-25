<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

/**
 * The signed browser cookie `wr_client` (#133). It carries a random id
 * that `IssueWaitingRoomTicket` counts new tickets against, so a network
 * full of people — a LAN party behind one NAT address — is many visitors,
 * not one (ADR-0047 point 5 as amended for #133). The per-browser cap is
 * the real limit; the per-IP counter only catches cookie-less arrivals
 * and each browser's first ticket of the hour.
 *
 * What it is not: it never admits anyone, never names a ticket and never
 * outranks the ticket cookie ({@see TicketCookie}) — it only decides which
 * counter a new ticket is charged to. The HMAC runs over
 * `client:{brandId}:{id}`, so it lives in its own signing domain — a
 * ticket cookie or a handoff token ({@see TicketHandoff}, `handoff:`) can
 * never pass as one, nor the other way round — and is bound to the brand
 * that minted it: on another brand it reads as no cookie at all.
 *
 * Age buys nothing. The cookie carries no issue time and the server keeps
 * no record of it, so a stock of cookies minted ahead would otherwise
 * bypass the network ceiling. `IssueWaitingRoomTicket` therefore charges
 * each browser's first ticket of every hourly window to the network, as
 * it does a cookie-less arrival; only the window's later tickets are the
 * browser's alone. Clearing cookies buys a new client, and that request
 * is charged to the network ceiling too.
 *
 * It is not personal data beyond a random ULID, and it carries no expiry
 * of its own beyond the cookie's year. Like the ticket cookie it is also
 * encrypted by the framework's `EncryptCookies` (it is not on the
 * exception list in `bootstrap/app.php`); the signature is what makes it
 * trustworthy regardless.
 */
final class ClientCookie
{
    public const NAME = 'wr_client';

    /** One year. */
    public const MINUTES = 525_600;

    public static function issue(string $brandId, string $clientId): string
    {
        return $clientId.'.'.self::signature($brandId, $clientId);
    }

    public static function parse(string $brandId, ?string $cookie): ?string
    {
        if ($cookie === null || $cookie === '') {
            return null;
        }

        $parts = explode('.', $cookie, 2);

        if (count($parts) !== 2 || $parts[0] === '') {
            return null;
        }

        [$clientId, $signature] = $parts;

        // Constant-time compare, as in TicketCookie::parse().
        return hash_equals(self::signature($brandId, $clientId), $signature) ? $clientId : null;
    }

    private static function signature(string $brandId, string $clientId): string
    {
        return hash_hmac('sha256', 'client:'.$brandId.':'.$clientId, (string) config('app.key'));
    }
}
