<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;

/**
 * Review focus 4 of the 0.24.0 plan: an LRU pass on the evictable cache
 * instance must not lose an idempotency replay (spec §3). The replay and its
 * lock live on the `persistent` store (the noeviction server, its own database);
 * the cache store is the `redis` one.
 *
 * Both stores are real Redis here, on the dev stack's (and CI's) one server:
 * phpunit.xml points `cache.persistent_store` at `array` for the rest of the
 * suite, so this file points it back at the real `persistent` store, which
 * sits on its own connection and database (`database.redis.persistent`).
 * The `redis` store is pointed at database 15 for this file, which nothing
 * else uses, so its flush below stands in for an eviction without clearing a
 * developer's running cache (database 1) on the shared server. That keeps the
 * assertion meaningful: had the middleware written to the `redis` store, the
 * entry would sit in database 15, the flush would remove it and the third
 * request would run the route again.
 */
beforeEach(function (): void {
    config(['cache.persistent_store' => 'persistent']);

    // RedisManager copies `database.redis` once, when the container first
    // builds it, and never reads the config again. Nothing in this test's
    // fresh application has asked for Redis yet, so a connection added to
    // the config here is still in the copy it takes; added after the first
    // Redis call, the store below would fail with "Redis connection
    // [idempotency-store-test] not configured". Forgetting the cache driver
    // makes the `redis` store pick the new connection up.
    config(['database.redis.idempotency-store-test' => [...config('database.redis.cache'), 'database' => '15']]);
    config(['cache.stores.redis.connection' => 'idempotency-store-test']);
    Cache::forgetDriver('redis');

    Route::middleware('api-v1')->prefix('v1')->post('probe-store-create', function () {
        static $n = 0;

        return response()->json(['n' => ++$n], 201);
    });
});

afterEach(function (): void {
    Cache::store('redis')->flush();
    Cache::forgetDriver('redis');
});

it('keeps the replay on the persistent store, beyond the reach of a cache-store eviction', function (): void {
    [, $token, $secret] = apiTokenFor(['platform.view-brands']);
    $headers = [...apiHeaders($secret), 'Idempotency-Key' => 'k-store'];
    $cacheKey = 'api-idem:'.$token->getKey().':'.hash('sha256', 'k-store');

    try {
        $this->postJson(apiUrl('probe-store-create'), ['a' => 1], $headers)->assertStatus(201)->assertJsonPath('n', 1);

        expect(config('cache.stores.persistent.connection'))->toBe('persistent')
            ->and(Cache::store('persistent')->has($cacheKey))->toBeTrue()
            ->and(Cache::store('redis')->has($cacheKey))->toBeFalse();

        $this->postJson(apiUrl('probe-store-create'), ['a' => 1], $headers)
            ->assertStatus(201)->assertJsonPath('n', 1)->assertHeader('Idempotent-Replayed', 'true');

        Cache::store('redis')->flush();

        $this->postJson(apiUrl('probe-store-create'), ['a' => 1], $headers)
            ->assertStatus(201)->assertJsonPath('n', 1)->assertHeader('Idempotent-Replayed', 'true');
    } finally {
        Cache::store('persistent')->forget($cacheKey);
    }
});
