<?php

declare(strict_types=1);

namespace Konventix\Commerce\WaitingRoom;

use Carbon\CarbonImmutable;

/**
 * The waiting room's queue and ticket book (ADR-0047 point 5), per brand.
 * `RedisWaitingRoomStore` is what every real environment binds to — a
 * sorted set for the queue plus a hash per ticket, atomic `ZPOPMIN`
 * admission — `ArrayWaitingRoomStore` is the same shapes held in PHP
 * arrays, bound only when `WAITING_ROOM_STORE=array` (the test suite,
 * `phpunit.xml`).
 *
 * A ticket id enqueued but never admitted, or admitted and past its
 * `expires_at`, is indistinguishable from one that never existed to every
 * method here except `intendedUrl()`/`ticketForUser()`, which a stale
 * ticket still answers until it is `forget()`-ten or its own TTL lapses —
 * mirrors a browser tab that still has the cookie.
 */
interface WaitingRoomStore
{
    /**
     * Adds a ticket to the tail of the brand's queue, records its intended
     * destination (and, for a signed-in visitor, the user mapping that
     * lets a second visit find the same ticket), and returns its
     * 1-based position.
     */
    public function enqueue(string $brandId, string $ticketId, string $intendedUrl, ?string $userId): int;

    /**
     * The ticket's 1-based position in the queue, or null once it has been
     * admitted (popped) or was never enqueued.
     */
    public function positionOf(string $brandId, string $ticketId): ?int;

    /**
     * Pops up to `$count` ticket ids off the head of the queue, in arrival
     * order — `ZPOPMIN` on the Redis store. Does not itself mark them
     * admitted; {@see markAdmitted()} does that, so the two steps stay
     * separate for the caller to run inside its own lock.
     *
     * @return list<string>
     */
    public function admitNext(string $brandId, int $count): array;

    /**
     * Stamps a popped ticket as admitted until `$expiresAt` — the two
     * timestamps a holding page (Task 13) would show.
     */
    public function markAdmitted(string $brandId, string $ticketId, CarbonImmutable $admittedAt, CarbonImmutable $expiresAt): void;

    /**
     * True while the ticket is admitted AND that admission has not yet
     * expired — a single check for both facts, since an expired admission
     * behaves exactly like never having one.
     */
    public function isAdmitted(string $brandId, string $ticketId): bool;

    /**
     * When the ticket's admission lapses, or null if it was never admitted.
     */
    public function admittedUntil(string $brandId, string $ticketId): ?CarbonImmutable;

    /**
     * How many tickets are currently queued for the brand.
     */
    public function depth(string $brandId): int;

    /**
     * The URL the ticket's holder was trying to reach when it was issued.
     */
    public function intendedUrl(string $brandId, string $ticketId): ?string;

    /**
     * Rank, admission state, intended URL and queue depth in one round trip
     * (0.24.2 A1) — what `/waiting-room/status` answers every five seconds
     * per queued visitor. `$ticketId` null reads depth only. Same meaning as
     * `positionOf()`, `isAdmitted()`, `intendedUrl()` and `depth()`.
     */
    public function snapshot(string $brandId, ?string $ticketId): WaitingRoomSnapshot;

    /**
     * The ticket id already issued to this signed-in user, if the store
     * still remembers one — so a second visit reuses it instead of
     * queueing twice.
     */
    public function ticketForUser(string $brandId, string $userId): ?string;

    /**
     * Removes a ticket entirely — from the queue if still queued, and its
     * own record either way.
     */
    public function forget(string $brandId, string $ticketId): void;

    /**
     * Records one more new-ticket attempt from this network and returns the
     * count so far in the current window. The network arrives as its
     * {@see NetworkKey} — a keyed hash of the IPv4 address or the IPv6
     * /64; the caller never passes a raw address. Since #133 this is the
     * network ceiling, charged for cookie-less arrivals and each browser's
     * first ticket of the hour ({@see ClientCookie}); the ceiling itself is
     * `IssueWaitingRoomTicket`'s call, not this store's; it only counts.
     */
    public function incrementIpAttempts(string $brandId, string $networkKey): int;

    /**
     * How many seconds are left before this network's attempt counter resets —
     * what the refusal's `Retry-After` header and its page both need in
     * order to say when to come back (#221). Falls back to the full window
     * when the counter carries no readable deadline, and never answers
     * less than a second, so a caller can put the number in a header
     * unchecked.
     */
    public function ipWindowResetsIn(string $brandId, string $networkKey): int;

    /**
     * Records one more new-ticket attempt from this browser only while its
     * counter has a running window — i.e. some ticket of this hour has
     * already been charged to it — and returns the count so far; returns 0
     * and changes nothing when the window is not running. The check and
     * the count are one atomic step: asked apart, a window that lapsed in
     * between was re-opened by the count without the network ever being
     * charged for it (#367). The caller charges the network for a
     * browser's first ticket of each window, which is what a 0 means, and
     * opens the window with {@see incrementClientAttempts()} only after the
     * network let it through, so a refusal by the network leaves the window
     * unopened.
     */
    public function incrementOpenClientAttempts(string $brandId, string $clientId): int;

    /**
     * Records one more new-ticket attempt from this browser (the random id
     * in its `wr_client` cookie, {@see ClientCookie}) and returns the count
     * so far in the current hour. The per-browser cap is
     * `IssueWaitingRoomTicket`'s call, not this store's; it only counts.
     */
    public function incrementClientAttempts(string $brandId, string $clientId): int;

    /**
     * How many seconds are left before this browser's attempt counter
     * resets — the per-browser refusal's `Retry-After`. Same contract as
     * {@see ipWindowResetsIn()}: the full window when there is no readable
     * deadline, never less than a second.
     */
    public function clientWindowResetsIn(string $brandId, string $clientId): int;

    /**
     * Stamps "an admission run happened for this brand, now" (Task 13) —
     * what `AdmitWaitingRoomBatch::handle()` calls on every run it reaches,
     * whether or not anyone was actually admitted, and what
     * `WaitingRoomCheck` reads back to tell "the tick is ticking" from
     * "the tick stopped".
     */
    public function recordAdmissionRun(string $brandId): void;

    /**
     * When the brand's last admission run happened, or null if none ever
     * has (or the record has since expired/been forgotten).
     */
    public function lastAdmissionAt(string $brandId): ?CarbonImmutable;

    /**
     * Forgets everything the store holds for one brand — the queue, every
     * ticket, the user mappings, both cap counters and the last admission
     * stamp — and returns how many entries went. Other brands are left
     * alone. Only the load test's reset between tiers calls this
     * (`konventix:load-test reset`, 0.24.0 Task 13): a live brand's
     * queue is never thrown away.
     */
    public function forgetBrand(string $brandId): int;
}
