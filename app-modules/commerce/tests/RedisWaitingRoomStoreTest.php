<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Konventix\Commerce\WaitingRoom\RedisWaitingRoomStore;

/**
 * `RedisWaitingRoomStore` against a real Redis connection (ADR-0047 point
 * 5). The rest of the suite drives `WaitingRoomStore` through
 * `ArrayWaitingRoomStore` only (`WAITING_ROOM_STORE=array`,
 * `phpunit.xml`), so nothing else guards phpredis' actual return shapes —
 * see `RedisWaitingRoomStore::admitNext()`'s docblock. This test skips
 * itself when Redis is unreachable rather than failing the whole suite on
 * an infrastructure gap, but it IS reachable in the dev container, so it
 * must actually run there, not skip.
 *
 * Helper names prefixed `redisWaitingRoom*` — Pest helpers are
 * process-global (.ai/rules/tests.md).
 */
function redisWaitingRoomReachable(): bool
{
    try {
        Redis::connection(config('commerce.waiting_room.connection'))->ping();

        return true;
    } catch (Throwable) {
        return false;
    }
}

/**
 * `del()` (and every other read/write command) auto-prepends the client's
 * configured key prefix, but `keys()` returns names that already carry
 * it — round-tripping a `keys()` result straight into `del()` therefore
 * double-prefixes and deletes nothing. Naming every key explicitly here,
 * unprefixed, the same way `RedisWaitingRoomStore`'s own private key
 * builders do, sidesteps that trap entirely.
 *
 * @param  list<string>  $keys
 */
function redisWaitingRoomCleanup(array $keys): void
{
    Redis::connection(config('commerce.waiting_room.connection'))->del(...$keys);
}

it('drives the real Redis store through arrival order, admission, and cleanup', function (): void {
    if (! redisWaitingRoomReachable()) {
        $this->markTestSkipped('waiting-room Redis unreachable');
    }

    $brandId = 'test-'.Str::ulid();
    $store = new RedisWaitingRoomStore;

    $first = (string) Str::ulid();
    $second = (string) Str::ulid();
    $third = (string) Str::ulid();
    $userId = 'user-1';
    $ipHash = hash('sha256', '203.0.113.1');
    $clientId = (string) Str::ulid();

    $keys = [
        "waiting-room:{$brandId}:queue",
        "waiting-room:{$brandId}:ticket:{$first}",
        "waiting-room:{$brandId}:ticket:{$second}",
        "waiting-room:{$brandId}:ticket:{$third}",
        "waiting-room:{$brandId}:user:{$userId}",
        "waiting-room:{$brandId}:ip:{$ipHash}",
        "waiting-room:{$brandId}:client:{$clientId}",
        "waiting-room:{$brandId}:last_admission",
    ];

    try {
        $store->enqueue($brandId, $first, 'https://example.test/shop', null);
        $store->enqueue($brandId, $second, 'https://example.test/cart', $userId);
        $store->enqueue($brandId, $third, 'https://example.test/shop/mug', null);

        expect($store->positionOf($brandId, $first))->toBe(1)
            ->and($store->positionOf($brandId, $second))->toBe(2)
            ->and($store->positionOf($brandId, $third))->toBe(3)
            ->and($store->depth($brandId))->toBe(3)
            ->and($store->ticketForUser($brandId, $userId))->toBe($second);

        // ZPOPMIN pops the head in arrival order and clears the popped
        // tickets' queue position — the third ticket moves up to 1.
        $admitted = $store->admitNext($brandId, 2);
        expect($admitted)->toBe([$first, $second])
            ->and($store->positionOf($brandId, $first))->toBeNull()
            ->and($store->positionOf($brandId, $second))->toBeNull()
            ->and($store->positionOf($brandId, $third))->toBe(1);

        $admittedAt = CarbonImmutable::now();
        $expiresAt = $admittedAt->addMinutes(30);
        $store->markAdmitted($brandId, $first, $admittedAt, $expiresAt);

        expect($store->isAdmitted($brandId, $first))->toBeTrue();

        $until = $store->admittedUntil($brandId, $first);
        expect($until)->toBeInstanceOf(CarbonImmutable::class)
            ->and($until->diffInSeconds($expiresAt, true))->toBeLessThan(2);

        expect($store->intendedUrl($brandId, $first))->toBe('https://example.test/shop');

        expect($store->incrementIpAttempts($brandId, $ipHash))->toBe(1)
            ->and($store->incrementIpAttempts($brandId, $ipHash))->toBe(2);

        expect($store->incrementClientAttempts($brandId, $clientId))->toBe(1)
            ->and($store->incrementClientAttempts($brandId, $clientId))->toBe(2)
            ->and($store->clientWindowResetsIn($brandId, $clientId))->toBeGreaterThan(0)
            ->and($store->clientWindowResetsIn($brandId, $clientId))->toBeLessThanOrEqual(3600);

        // Both counters carry their one-hour deadline from the first
        // increment on (-1 would mean a key that never expires).
        $redis = Redis::connection(config('commerce.waiting_room.connection'));
        expect((int) $redis->ttl("waiting-room:{$brandId}:ip:{$ipHash}"))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600)
            ->and((int) $redis->ttl("waiting-room:{$brandId}:client:{$clientId}"))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600);

        $store->forget($brandId, $first);
        expect($store->intendedUrl($brandId, $first))->toBeNull();

        // Task 13: the admission tick's own heartbeat, read back by
        // WaitingRoomCheck.
        expect($store->lastAdmissionAt($brandId))->toBeNull();

        $before = CarbonImmutable::now();
        $store->recordAdmissionRun($brandId);
        $recordedAt = $store->lastAdmissionAt($brandId);

        expect($recordedAt)->toBeInstanceOf(CarbonImmutable::class)
            ->and($recordedAt->diffInSeconds($before, true))->toBeLessThan(2);
    } finally {
        redisWaitingRoomCleanup($keys);
    }
});

it('forgets one brand entirely on the real Redis store and leaves the others alone', function (): void {
    if (! redisWaitingRoomReachable()) {
        $this->markTestSkipped('waiting-room Redis unreachable');
    }

    $brandId = 'test-'.Str::ulid();
    $otherBrandId = 'test-'.Str::ulid();
    $store = new RedisWaitingRoomStore;
    $ipHash = hash('sha256', '203.0.113.2');
    $clientId = (string) Str::ulid();
    $kept = (string) Str::ulid();

    try {
        $store->enqueue($brandId, (string) Str::ulid(), 'https://example.test/shop', 'user-1');
        $store->enqueue($brandId, (string) Str::ulid(), 'https://example.test/shop', null);
        $store->incrementIpAttempts($brandId, $ipHash);
        $store->incrementClientAttempts($brandId, $clientId);
        $store->recordAdmissionRun($brandId);
        $store->enqueue($otherBrandId, $kept, 'https://example.test/shop', null);

        // Queue, two ticket hashes, the user mapping, both counters and the
        // admission stamp: seven keys, and every one of them goes.
        expect($store->forgetBrand($brandId))->toBe(7)
            ->and($store->depth($brandId))->toBe(0)
            ->and($store->ticketForUser($brandId, 'user-1'))->toBeNull()
            ->and($store->incrementOpenClientAttempts($brandId, $clientId))->toBe(0)
            ->and($store->incrementIpAttempts($brandId, $ipHash))->toBe(1)
            ->and($store->lastAdmissionAt($brandId))->toBeNull()
            ->and($store->positionOf($otherBrandId, $kept))->toBe(1);
    } finally {
        $store->forgetBrand($brandId);
        $store->forgetBrand($otherBrandId);
    }
});

it('answers rank, depth, admission and url from one Lua call on the real Redis store', function (): void {
    if (! redisWaitingRoomReachable()) {
        $this->markTestSkipped('waiting-room Redis unreachable');
    }

    $brandId = 'test-'.Str::ulid();
    $store = new RedisWaitingRoomStore;
    $first = (string) Str::ulid();
    $second = (string) Str::ulid();
    $keys = ["waiting-room:{$brandId}:queue", "waiting-room:{$brandId}:ticket:{$first}", "waiting-room:{$brandId}:ticket:{$second}", "waiting-room:{$brandId}:ticket:"];

    try {
        $store->enqueue($brandId, $first, 'https://example.test/shop', null);
        $store->enqueue($brandId, $second, 'https://example.test/cart', null);

        $queued = $store->snapshot($brandId, $second);
        expect($queued->position)->toBe(2)->and($queued->admitted)->toBeFalse()->and($queued->depth)->toBe(2);

        $store->admitNext($brandId, 1);
        $store->markAdmitted($brandId, $first, CarbonImmutable::now(), CarbonImmutable::now()->addMinutes(30));

        $admitted = $store->snapshot($brandId, $first);
        expect($admitted->position)->toBeNull()->and($admitted->admitted)->toBeTrue()
            ->and($admitted->intendedUrl)->toBe('https://example.test/shop')->and($admitted->depth)->toBe(1);

        $store->markAdmitted($brandId, $first, CarbonImmutable::now()->subHour(), CarbonImmutable::now()->subMinute());
        expect($store->snapshot($brandId, $first)->admitted)->toBeFalse();

        $unknown = $store->snapshot($brandId, (string) Str::ulid());
        expect($unknown->position)->toBeNull()->and($unknown->admitted)->toBeFalse()->and($unknown->intendedUrl)->toBeNull();

        expect($store->snapshot($brandId, null)->depth)->toBe(1);
    } finally {
        redisWaitingRoomCleanup($keys);
    }
});

it('counts a browser only inside a running window on the real Redis store, and never re-opens a lapsed one (#367)', function (): void {
    if (! redisWaitingRoomReachable()) {
        $this->markTestSkipped('waiting-room Redis unreachable');
    }

    $brandId = 'test-'.Str::ulid();
    $store = new RedisWaitingRoomStore;
    $clientId = (string) Str::ulid();
    $key = "waiting-room:{$brandId}:client:{$clientId}";
    $redis = Redis::connection(config('commerce.waiting_room.connection'));

    try {
        // No window yet: the answer is 0 and nothing is created, so the
        // caller can charge the network before it opens the window.
        expect($store->incrementOpenClientAttempts($brandId, $clientId))->toBe(0)
            ->and((int) $redis->exists($key))->toBe(0);

        // Opened by the plain increment, the window counts on from there and
        // keeps the deadline it was seeded with.
        expect($store->incrementClientAttempts($brandId, $clientId))->toBe(1)
            ->and($store->incrementOpenClientAttempts($brandId, $clientId))->toBe(2)
            ->and($store->incrementOpenClientAttempts($brandId, $clientId))->toBe(3)
            ->and((int) $redis->ttl($key))->toBeGreaterThan(0)->toBeLessThanOrEqual(3600);

        // The window lapses (the key expires): between a caller's question
        // and its count there is no step left in which the count could
        // re-seed it — the answer is 0 again and the key stays gone.
        $redis->del($key);

        expect($store->incrementOpenClientAttempts($brandId, $clientId))->toBe(0)
            ->and((int) $redis->exists($key))->toBe(0);
    } finally {
        redisWaitingRoomCleanup([$key]);
    }
});
