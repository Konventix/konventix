<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Platform\Brands\BrandSlugs;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Observability\Metrics;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issues, or re-reads, the visitor's waiting-room ticket (ADR-0047 point
 * 5). Three cases, checked in order — each one that matches skips the
 * rest, so a returning visitor never spends a second slot of either cap
 * or loses their place in the queue:
 *
 * 1. The request already carries a signed cookie naming a ticket the store
 *    still knows (queued or admitted) — reused as-is. A forged or stale
 *    cookie (wrong signature, or a ticket the store has forgotten) reads
 *    as no cookie at all.
 * 2. No usable cookie, but the visitor is signed in and the store
 *    remembers a ticket for this user that the store still knows (same
 *    check as case 1) — reused, so switching devices or clearing cookies
 *    does not queue the same person twice. The user→ticket mapping
 *    outlives an admission (`RedisWaitingRoomStore::USER_TTL_SECONDS`,
 *    two hours, versus `admission_ttl_minutes`, thirty by default), so
 *    without this check a user whose admission has lapsed but whose
 *    mapping has not would get back a ticket that is neither queued nor
 *    admitted — stuck until the mapping itself expires.
 * 3. Neither — a genuinely new arrival, including a signed-in user whose
 *    remembered ticket the store no longer knows. Only here are the caps
 *    charged, in this order: for a cookie-less arrival and for each
 *    browser's first ticket of the hour ({@see ClientCookie}), the network
 *    ceiling (`commerce.waiting_room.ip_cap`, 200 an hour); then, always,
 *    the per-browser cap (`client_cap`, 5 an hour). Then a fresh ticket is
 *    enqueued — `enqueue()` overwrites the user mapping too, so case 2
 *    finds the new ticket next time.
 *
 * Why two counters (#133): a LAN party is one NAT address, so a per-IP
 * cap of five let five people queue and refused the rest of the hall. The
 * browser cookie is the visitor; the address is only a sanity ceiling,
 * charged for cookie-less arrivals and each browser's first ticket of the
 * hour. That second charge is what keeps cookies minted ahead from
 * bypassing it: the cookie has no issue time and no server-side record,
 * so its age buys nothing. A person behind a NAT spends one slot of the
 * ceiling per hour, however many tickets they take. A browser without a cookie is handed one here
 * (`WaitingRoomTicket::$issuedClientId`) only in case 3, after the
 * network ceiling has let it through, and the gate sets it on the
 * redirect. Cases 1 and 2 charge nothing and so hand out no cookie: were
 * they to, repeating a request with a known ticket would mint uncharged
 * cookies without end, each worth another `client_cap` tickets. A refusal
 * aborts before the redirect exists, so a refused cookie-less visitor
 * stays cookie-less and is charged to the network again next time. Every
 * browser window is opened by a network charge, so the effective bound
 * per address is `ip_cap × client_cap` new tickets an hour (200 × 5 =
 * 1,000 by default).
 *
 * The network the ceiling counts is the IPv4 address, or the /64 of an
 * IPv6 address — a subscriber is handed a whole /64, so counting each
 * address would give one household practically unlimited counters — and
 * its counter is keyed with an HMAC on `app.key`, not a bare hash
 * ({@see NetworkKey}, #367).
 *
 * Once a cap is spent the refusal says so (#221): a 429 carrying
 * `Retry-After` in seconds until that counter's own window resets, and a
 * message naming the wait and whether the browser or the network ran out,
 * rendered by `resources/views/errors/429.blade.php`. The address the
 * network ceiling counts is that of `$request->ip()`, which believes
 * `X-Forwarded-For` only from a proxy in `TRUSTED_PROXIES` (#178): a
 * spoofer is capped at the ceiling of whatever address the proxy list
 * lets it claim. With the redirect loop closed (#221) a cookie-less walk
 * now costs one slot of the network ceiling, not one of five.
 */
final class IssueWaitingRoomTicket
{
    private const DEFAULT_CLIENT_CAP = 5;

    private const DEFAULT_IP_CAP = 200;

    public function __construct(private readonly WaitingRoomStore $store) {}

    public function handle(Brand $brand, Request $request): WaitingRoomTicket
    {
        $brandId = $brand->getKey();

        $rawCookie = $request->cookie(TicketCookie::name($brandId));
        $cookieTicketId = TicketCookie::parse(is_string($rawCookie) ? $rawCookie : null);

        if ($cookieTicketId !== null && $this->isKnown($brandId, $cookieTicketId)) {
            return $this->ticketFor($brandId, $cookieTicketId, null);
        }

        $userId = $request->user()?->getAuthIdentifier();
        $userId = $userId === null ? null : (string) $userId;

        if ($userId !== null) {
            $existing = $this->store->ticketForUser($brandId, $userId);

            if ($existing !== null && $this->isKnown($brandId, $existing)) {
                return $this->ticketFor($brandId, $existing, null);
            }
        }

        // The network first, then the browser. The network is charged for
        // a browser that brought no valid cookie AND for a remembered
        // browser's first ticket of each hour: the cookie has no issue time
        // and no server-side record, so without that charge a stock of
        // cookies minted ahead would bypass the ceiling. The browser's
        // counter is first asked to count only inside a window that is
        // already running — one atomic step, so a window that lapses
        // between the question and the count cannot be re-opened uncharged
        // (#367) — and only a closed window is charged to the network, and
        // then opened. A network refusal leaves the browser's window
        // unopened and the next try is charged again. A client id is minted
        // only here, after the ceiling let the request through — never in
        // cases 1 and 2, which charge nothing.
        $rawClient = $request->cookie(ClientCookie::NAME);
        $clientId = ClientCookie::parse($brandId, is_string($rawClient) ? $rawClient : null);
        $issuedClientId = null;
        $attempts = $clientId === null ? 0 : $this->store->incrementOpenClientAttempts($brandId, $clientId);

        if ($attempts === 0) {
            $this->chargeNetwork($brandId, $request);

            if ($clientId === null) {
                $clientId = $issuedClientId = (string) Str::ulid();
            }

            $attempts = $this->store->incrementClientAttempts($brandId, $clientId);
        }

        if ($attempts > $this->configuredCap('commerce.waiting_room.client_cap', self::DEFAULT_CLIENT_CAP)) {
            $this->refuse($brandId, 'client', $this->store->clientWindowResetsIn($brandId, $clientId));
        }

        $ticketId = (string) Str::ulid();
        $this->store->enqueue($brandId, $ticketId, $request->fullUrl(), $userId);

        return $this->ticketFor($brandId, $ticketId, $issuedClientId);
    }

    /**
     * One slot of the network ceiling for this request's network, or the
     * `ip` refusal once the ceiling is spent. The network is the IPv4
     * address or the IPv6 /64, and is counted under a keyed hash of it
     * ({@see NetworkKey}). Concurrent first tickets of one browser may each
     * be charged here; that errs towards the network, which is the safe
     * side.
     */
    private function chargeNetwork(string $brandId, Request $request): void
    {
        $networkKey = NetworkKey::of($brandId, $request->ip());

        if ($this->store->incrementIpAttempts($brandId, $networkKey) > $this->configuredCap('commerce.waiting_room.ip_cap', self::DEFAULT_IP_CAP)) {
            $this->refuse($brandId, 'ip', $this->store->ipWindowResetsIn($brandId, $networkKey));
        }
    }

    /**
     * A cap from config, or its default when the value is zero or not an
     * integer — a zero cap would refuse every visitor, and a non-numeric
     * env var casts to exactly that (`HostedPaymentProbe::configuredOrDefault()`).
     */
    private function configuredCap(string $key, int $fallback): int
    {
        $value = config($key);

        return is_int($value) && $value > 0 ? $value : $fallback;
    }

    /**
     * The refusal either cap answers with. `Retry-After` is the seconds the
     * spent counter's window still has to run, which is exactly when a new
     * ticket becomes available again, and the message repeats it in words
     * so the rendered page says the same thing the header does.
     *
     * Every refusal is counted on `waiting_room_tickets_refused_total` by
     * brand and cap and logged as a warning. The log line carries the cap
     * and the wait only: `RequestContext` adds brand and route, and the
     * address (raw or hashed) and the client id never go in. `Metrics`
     * reports a storage failure itself, so counting cannot turn a 429
     * into a 500.
     *
     * @param  'client'|'ip'  $cap
     */
    private function refuse(string $brandId, string $cap, int $retryAfter): never
    {
        app(Metrics::class)->increment('waiting_room_tickets_refused_total', ['brand' => BrandSlugs::of($brandId), 'cap' => $cap]);
        Log::warning('Waiting room refused a new ticket.', ['cap' => $cap, 'retry_after' => $retryAfter]);

        abort(
            Response::HTTP_TOO_MANY_REQUESTS,
            $this->waitMessage($cap, $retryAfter),
            ['Retry-After' => (string) $retryAfter],
        );
    }

    /**
     * Whole minutes once the wait is a minute or more — a visitor reads
     * "about 47 minutes" and knows what to do with it, where "2820
     * seconds" is arithmetic homework. Under a minute it stays in seconds
     * rather than rounding up to a minute that has already passed. The
     * keys are spelled out per cap, not assembled, so the catalog scanner
     * and a reader both see every sentence whole.
     */
    private function waitMessage(string $cap, int $retryAfter): string
    {
        if ($retryAfter < 60) {
            return trans_choice(
                $cap === 'client'
                    ? 'The waiting room has handed out every ticket it can for this browser in the past hour. Please try again in about a second.|The waiting room has handed out every ticket it can for this browser in the past hour. Please try again in about :count seconds.'
                    : 'The waiting room has handed out every ticket it can for your network in the past hour. Please try again in about a second.|The waiting room has handed out every ticket it can for your network in the past hour. Please try again in about :count seconds.',
                max(1, $retryAfter),
            );
        }

        return trans_choice(
            $cap === 'client'
                ? 'The waiting room has handed out every ticket it can for this browser in the past hour. Please try again in about a minute.|The waiting room has handed out every ticket it can for this browser in the past hour. Please try again in about :count minutes.'
                : 'The waiting room has handed out every ticket it can for your network in the past hour. Please try again in about a minute.|The waiting room has handed out every ticket it can for your network in the past hour. Please try again in about :count minutes.',
            (int) ceil($retryAfter / 60),
        );
    }

    private function isKnown(string $brandId, string $ticketId): bool
    {
        return $this->store->isAdmitted($brandId, $ticketId) || $this->store->positionOf($brandId, $ticketId) !== null;
    }

    private function ticketFor(string $brandId, string $ticketId, ?string $issuedClientId): WaitingRoomTicket
    {
        return new WaitingRoomTicket(
            id: $ticketId,
            position: $this->store->positionOf($brandId, $ticketId),
            isAdmitted: $this->store->isAdmitted($brandId, $ticketId),
            issuedClientId: $issuedClientId,
        );
    }
}
