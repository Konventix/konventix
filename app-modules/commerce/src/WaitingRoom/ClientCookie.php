<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

/**
 * The signed browser cookie `wr_client` (#133). It carries a random id
 * that `IssueWaitingRoomTicket` counts new tickets against, so a network
 * full of people — a LAN party behind one NAT address — is many visitors,
 * not one (ADR-0047 point 5 as amended for #133). The per-browser cap is
 * the real limit; the per-IP counter only catches arrivals without this
 * cookie.
 *
 * What it is not: it never admits anyone, never names a ticket and never
 * outranks the ticket cookie ({@see TicketCookie}) — it only decides which
 * counter a new ticket is charged to. The HMAC runs over `client:`.$id, so
 * it lives in its own signing domain: a ticket cookie or a handoff token
 * ({@see TicketHandoff}, `handoff:`) can never pass as one, nor the other
 * way round. Clearing cookies buys a new client, and the request that
 * arrives without one is charged to the network ceiling instead.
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

    public static function issue(string $clientId): string
    {
        return $clientId.'.'.self::signature($clientId);
    }

    public static function parse(?string $cookie): ?string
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
        return hash_equals(self::signature($clientId), $signature) ? $clientId : null;
    }

    private static function signature(string $clientId): string
    {
        return hash_hmac('sha256', 'client:'.$clientId, (string) config('app.key'));
    }
}
