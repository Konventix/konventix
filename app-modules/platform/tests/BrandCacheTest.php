<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Redis;
use Konventix\Platform\Caching\BrandCache;

it('remembers per brand and forgets after a bump', function (): void {
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function () use ($cache, &$calls): void {
        $cache->remember('b1', 'menu', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    $read();
    $read();
    expect($calls)->toBe(1);

    $cache->bump('b1');
    $read();
    expect($calls)->toBe(2);
});

it('keeps brands apart', function (): void {
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'k', fn (): string => 'one');

    expect($cache->remember('b2', 'k', fn (): string => 'two'))->toBe('two');
});

it('keeps a bump of one brand away from another', function (): void {
    $cache = app(BrandCache::class);
    $calls = 0;
    $cache->remember('b2', 'k', function () use (&$calls): string {
        $calls++;

        return 'two';
    });

    $cache->bump('b1');
    $cache->remember('b2', 'k', fn (): string => 'recomputed');

    expect($calls)->toBe(1);
});

it('starts a fresh version when the version key was evicted', function (): void {
    $calls = 0;
    $read = function () use (&$calls): void {
        // Each read is its own request: the version memo dies with it.
        app()->forgetScopedInstances();
        app(BrandCache::class)->remember('b1', 'menu', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    $read();
    $before = app(BrandCache::class)->version('b1');

    // An LRU pass drops the version key but not the entry under it: falling
    // back to 0 (or any number used before) would serve that entry again.
    Cache::store(config('cache.brand_store'))->forget('brand-cache:v:b1');

    $read();

    expect($calls)->toBe(2)
        ->and(app(BrandCache::class)->version('b1'))->toBeGreaterThan(0)->not->toBe($before);
});

it('keeps the global keys under their own version', function (): void {
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function () use ($cache, &$calls): void {
        $cache->rememberGlobal('host:brand:example.test', function () use (&$calls): array {
            $calls++;

            return ['id' => 'b1'];
        });
    };

    $read();
    $cache->bump('b1');
    $read();
    expect($calls)->toBe(1);

    $cache->bumpGlobal();
    $read();
    expect($calls)->toBe(2);
});

it('keeps its own candidate when the version key is gone again before the re-read', function (): void {
    // The null store keeps nothing: `add` and the re-read both come back
    // empty, which is what an eviction between the two looks like.
    config(['cache.stores.brand-null' => ['driver' => 'null'], 'cache.brand_store' => 'brand-null']);

    expect(app(BrandCache::class)->version('b1'))->toBeGreaterThan(1_000_000_000_000_000);
});

it('names the release dev when the version is empty', function (): void {
    config(['app.version' => '']);
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'k', fn (): string => 'x');

    $version = $cache->version('b1');

    expect(Cache::store(config('cache.brand_store'))->get("brand-cache:b1:v{$version}:dev:k")['value'] ?? null)->toBe('x');
});

it('reads each version once per request and sees its own bump', function (): void {
    $cache = app(BrandCache::class);
    $cache->version('b1');

    $reads = 0;
    Event::listen(CacheHit::class, function (CacheHit $event) use (&$reads): void {
        if (str_starts_with($event->key, 'brand-cache:v:')) {
            $reads++;
        }
    });

    $calls = 0;
    $read = function () use ($cache, &$calls): void {
        $cache->remember('b1', 'menu', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    $read();
    $read();
    $cache->remember('b1', 'footer', fn (): array => []);
    expect($reads)->toBe(0);

    $cache->bump('b1');
    $read();
    expect($calls)->toBe(2);
});

it('sees a bump made elsewhere on the next request', function (): void {
    $cache = app(BrandCache::class);
    $before = $cache->version('b1');

    // Another process: its own instance, the same store.
    (new BrandCache)->bump('b1');
    expect($cache->version('b1'))->toBe($before);

    app()->forgetScopedInstances();
    expect(app(BrandCache::class)->version('b1'))->toBe($before + 1);
});

it('bumps past an evicted version key on redis in one step', function (): void {
    $prefix = 'brand-cache-probe-'.bin2hex(random_bytes(4)).':';
    config([
        'cache.stores.brand-redis-probe' => ['driver' => 'redis', 'connection' => 'cache', 'lock_connection' => 'cache', 'prefix' => $prefix],
        'cache.brand_store' => 'brand-redis-probe',
    ]);
    $store = Cache::store('brand-redis-probe');

    try {
        $cache = app(BrandCache::class);
        $first = $cache->version('b1');

        $cache->bump('b1');
        expect($cache->version('b1'))->toBe($first + 1)
            ->and((int) $store->get('brand-cache:v:b1'))->toBe($first + 1);

        // Evicted between requests: the script starts a fresh generation
        // rather than letting INCR restart the key at 1.
        $store->forget('brand-cache:v:b1');
        app()->forgetScopedInstances();
        app(BrandCache::class)->bump('b1');

        $after = (int) $store->get('brand-cache:v:b1');
        expect($after)->toBeGreaterThan($first + 1)
            ->and(Redis::connection('cache')->ttl($prefix.'brand-cache:v:b1'))->toBeGreaterThan(0);
    } finally {
        $store->forget('brand-cache:v:b1');
    }
});

it('remembers inside a scope and recomputes only that scope after bumpScope', function (): void {
    $cache = app(BrandCache::class);
    $calls = ['a' => 0, 'b' => 0];
    $read = function (string $scope) use ($cache, &$calls): string {
        return $cache->rememberIn('b1', $scope, 'k', function () use (&$calls, $scope): string {
            $calls[$scope]++;

            return $scope;
        });
    };

    $read('a');
    $read('a');
    $read('b');
    expect($calls)->toBe(['a' => 1, 'b' => 1]);

    $cache->bumpScope('b1', 'a');
    $read('a');
    $read('b');
    expect($calls)->toBe(['a' => 2, 'b' => 1]);
});

it('invalidates scoped values on a brand bump and keeps scoped and unscoped keys apart', function (): void {
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function () use ($cache, &$calls): string {
        return $cache->rememberIn('b1', 'shop', 'k', function () use (&$calls): string {
            $calls++;

            return 'scoped';
        });
    };

    expect($cache->remember('b1', 'k', fn (): string => 'plain'))->toBe('plain')
        ->and($read())->toBe('scoped');
    $read();
    expect($calls)->toBe(1);

    $cache->bump('b1');
    $read();
    expect($calls)->toBe(2)
        ->and($cache->remember('b1', 'k', fn (): string => 'plain'))->toBe('plain');

    $cache->bumpScope('b1', 'shop');
    expect($cache->remember('b1', 'k', fn (): string => 'recomputed'))->toBe('plain');
});

it('keeps a scope bump away from other brands', function (): void {
    $cache = app(BrandCache::class);
    $cache->rememberIn('b2', 'shop', 'k', fn (): string => 'two');

    $cache->bumpScope('b1', 'shop');

    expect($cache->rememberIn('b2', 'shop', 'k', fn (): string => 'recomputed'))->toBe('two');
});

it('reads each scope version once per request, sees its own bump and another process on the next request', function (): void {
    $cache = app(BrandCache::class);
    $before = $cache->scopeVersion('b1', 'policies');

    $reads = 0;
    Event::listen(CacheHit::class, function (CacheHit $event) use (&$reads): void {
        if (str_starts_with($event->key, 'brand-cache:sv:')) {
            $reads++;
        }
    });

    $cache->rememberIn('b1', 'policies', 'a', fn (): array => ['x']);
    $cache->rememberIn('b1', 'policies', 'b', fn (): array => ['y']);
    expect($reads)->toBe(0);

    (new BrandCache)->bumpScope('b1', 'policies');
    expect($cache->scopeVersion('b1', 'policies'))->toBe($before);

    app()->forgetScopedInstances();
    expect(app(BrandCache::class)->scopeVersion('b1', 'policies'))->toBe($before + 1);

    $fresh = app(BrandCache::class);
    $fresh->bumpScope('b1', 'policies');
    expect($fresh->scopeVersion('b1', 'policies'))->toBe($before + 2);
});

it('starts a fresh scope version when the scope version key was evicted', function (): void {
    $calls = 0;
    $read = function () use (&$calls): void {
        app()->forgetScopedInstances();
        app(BrandCache::class)->rememberIn('b1', 'policies', 'k', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    $read();
    $before = app(BrandCache::class)->scopeVersion('b1', 'policies');
    Cache::store(config('cache.brand_store'))->forget('brand-cache:sv:b1:policies');
    $read();

    expect($calls)->toBe(2)
        ->and(app(BrandCache::class)->scopeVersion('b1', 'policies'))->toBeGreaterThan(0)->not->toBe($before);
});

it('lets the ttl closure pick the ttl of a scoped value', function (): void {
    $cache = app(BrandCache::class);
    $cache->rememberIn('b1', 'shop', 'k', fn (): array => ['id' => null], static fn (array $v): int => $v['id'] === null ? 30 : 600);

    expect($cache->rememberIn('b1', 'shop', 'k', fn (): array => ['id' => 'x']))->toBe(['id' => null]);
});

it('forgets one key at the current version and leaves the others', function (): void {
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'avatar:u1', fn (): array => ['url' => 'a']);
    $cache->remember('b1', 'avatar:u2', fn (): array => ['url' => 'b']);

    $cache->forget('b1', 'avatar:u1');

    expect($cache->remember('b1', 'avatar:u1', fn (): array => ['url' => 'new']))->toBe(['url' => 'new'])
        ->and($cache->remember('b1', 'avatar:u2', fn (): array => ['url' => 'x']))->toBe(['url' => 'b']);
});

it('moves the global version with bumpGlobal', function (): void {
    $cache = app(BrandCache::class);
    $before = $cache->globalVersion();

    $cache->bumpGlobal();

    expect($cache->globalVersion())->toBe($before + 1);
});

it('bumps a scope past an evicted version key on redis in one step', function (): void {
    $prefix = 'brand-cache-scope-probe-'.bin2hex(random_bytes(4)).':';
    config([
        'cache.stores.brand-redis-probe' => ['driver' => 'redis', 'connection' => 'cache', 'lock_connection' => 'cache', 'prefix' => $prefix],
        'cache.brand_store' => 'brand-redis-probe',
    ]);
    $store = Cache::store('brand-redis-probe');

    try {
        $cache = app(BrandCache::class);
        $first = $cache->scopeVersion('b1', 'policies');
        $cache->bumpScope('b1', 'policies');
        expect($cache->scopeVersion('b1', 'policies'))->toBe($first + 1);

        $store->forget('brand-cache:sv:b1:policies');
        app()->forgetScopedInstances();
        app(BrandCache::class)->bumpScope('b1', 'policies');

        expect((int) $store->get('brand-cache:sv:b1:policies'))->toBeGreaterThan($first + 1)
            ->and(Redis::connection('cache')->ttl($prefix.'brand-cache:sv:b1:policies'))->toBeGreaterThan(0);
    } finally {
        $store->forget('brand-cache:sv:b1:policies');
    }
});

it('bumps a scope only after the surrounding transaction commits', function (): void {
    $cache = app(BrandCache::class);
    $before = $cache->scopeVersion('b1', 'shop');

    DB::transaction(function () use ($cache, $before): void {
        $cache->bumpScopeAfterCommit('b1', 'shop');

        expect($cache->scopeVersion('b1', 'shop'))->toBe($before);
    });

    expect($cache->scopeVersion('b1', 'shop'))->not->toBe($before);
});

it('does not bump a scope when the transaction rolls back', function (): void {
    $cache = app(BrandCache::class);
    $before = $cache->scopeVersion('b1', 'shop');

    try {
        DB::transaction(function () use ($cache): void {
            $cache->bumpScopeAfterCommit('b1', 'shop');

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect($cache->scopeVersion('b1', 'shop'))->toBe($before);
});

/**
 * The fill lock (D-PLT-15): past its TTL a value is refilled by one reader
 * while the others keep the stale one, so a hot key expiring under load is
 * one computation. Concurrency is simulated the only way one process can: a
 * second reader (its own instance, the same store) reads while the first is
 * still inside its refill.
 */
it('keeps a value fresh for its ttl and in the store a short grace beyond it', function (): void {
    // Frozen, so a second boundary between a write and its check cannot shift a TTL.
    $this->freezeTime();
    $written = [];
    Event::listen(KeyWritten::class, function (KeyWritten $event) use (&$written): void {
        if (str_ends_with($event->key, ':long') || str_ends_with($event->key, ':short')) {
            $written[] = [$event->seconds, $event->value['freshUntil'] - now()->getTimestamp()];
        }
    });

    $cache = app(BrandCache::class);
    $cache->remember('b1', 'long', fn (): array => ['x'], 600);
    $cache->remember('b1', 'short', fn (): array => ['y'], 10);

    // Stored for TTL + grace, fresh for the TTL; the grace is at most the TTL.
    expect($written)->toBe([[600 + BrandCache::STALE_SECONDS, 600], [20, 10]]);
});

it('serves the stale value to a second reader while the first refills it', function (): void {
    $this->freezeTime();
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'menu', fn (): array => ['old'], 10);
    $this->travel(11)->seconds();

    $seenMeanwhile = null;
    $refilled = $cache->remember('b1', 'menu', function () use (&$seenMeanwhile): array {
        // Another request reads the same key while this one holds the lock:
        // it must not compute, only serve what is there.
        $seenMeanwhile = (new BrandCache)->remember('b1', 'menu', fn (): never => throw new LogicException('a second refill'), 10);

        return ['new'];
    }, 10);

    expect($refilled)->toBe(['new'])
        ->and($seenMeanwhile)->toBe(['old'])
        ->and((new BrandCache)->remember('b1', 'menu', fn (): array => ['newer'], 10))->toBe(['new']);
});

it('serves the stale scoped value while the scope is refilled', function (): void {
    $this->freezeTime();
    $cache = app(BrandCache::class);
    $cache->rememberIn('b1', 'shop', 'k', fn (): string => 'old', 10);
    $this->travel(11)->seconds();

    $seenMeanwhile = null;
    $cache->rememberIn('b1', 'shop', 'k', function () use (&$seenMeanwhile): string {
        $seenMeanwhile = (new BrandCache)->rememberIn('b1', 'shop', 'k', fn (): never => throw new LogicException('a second refill'), 10);

        return 'new';
    }, 10);

    expect($seenMeanwhile)->toBe('old');
});

it('gives the fill lock back after a refill, also when the refill throws', function (): void {
    $this->freezeTime();
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function (string $answer) use ($cache, &$calls): string {
        return $cache->remember('b1', 'k', function () use (&$calls, $answer): string {
            $calls++;

            return $answer === 'throw' ? throw new RuntimeException('refill failed') : $answer;
        }, 10);
    };

    $read('one');
    $this->travel(11)->seconds();
    expect(fn () => $read('throw'))->toThrow(RuntimeException::class, 'refill failed');

    // Had the failed refill kept the lock, this reader would get the stale
    // 'one' for the lock's lifetime instead of refilling.
    expect($read('two'))->toBe('two')
        ->and($calls)->toBe(3);

    // And after a refill that worked, the next expiry is refilled again.
    $this->travel(11)->seconds();
    expect($read('three'))->toBe('three')
        ->and($calls)->toBe(4);
});

it('computes a value past its grace like any miss, and never serves a stale value across a bump', function (): void {
    $this->freezeTime();
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'k', fn (): string => 'one', 10);

    $this->travel(10 + 10 + 1)->seconds();
    expect($cache->remember('b1', 'k', fn (): string => 'two', 10))->toBe('two');

    $this->travel(11)->seconds();
    $cache->bump('b1');
    expect($cache->remember('b1', 'k', fn (): string => 'three', 10))->toBe('three');
});

/**
 * A write is never followed by a stale read (D-PLT-15): the stale value is
 * only ever served under the key it was stored at, and a bump moves the key
 * while a forget removes the entry, so the reader after either computes —
 * even while another request still holds the old value's fill lock.
 */
it('reads fresh after a bump or a forget, even while another request is refilling the stale value', function (): void {
    $this->freezeTime();
    $cache = app(BrandCache::class);
    $cache->remember('b1', 'menu', fn (): string => 'before', 10);
    $cache->rememberIn('b1', 'shop', 'k', fn (): string => 'before', 10);
    $cache->remember('b1', 'avatar', fn (): string => 'before', 10);
    $this->travel(11)->seconds();

    $seen = [];
    $cache->remember('b1', 'avatar', function () use (&$seen): string {
        // While this request holds the avatar's fill lock, another one writes
        // and reads back in the same request flow.
        $writer = new BrandCache;
        $writer->forget('b1', 'avatar');
        $seen['forget'] = $writer->remember('b1', 'avatar', fn (): string => 'after', 10);

        return 'before, refilled';
    }, 10);

    $cache->rememberIn('b1', 'shop', 'k', function () use (&$seen): string {
        $writer = new BrandCache;
        $writer->bumpScope('b1', 'shop');
        $seen['scope'] = $writer->rememberIn('b1', 'shop', 'k', fn (): string => 'after', 10);

        return 'before, refilled';
    }, 10);

    // The next request reads the scope's new generation, never the late
    // refill of the old one.
    expect((new BrandCache)->rememberIn('b1', 'shop', 'k', fn (): string => 'x', 10))->toBe('after');

    $cache->remember('b1', 'menu', function () use (&$seen): string {
        $writer = new BrandCache;
        $writer->bump('b1');
        $seen['brand'] = $writer->remember('b1', 'menu', fn (): string => 'after', 10);

        return 'before, refilled';
    }, 10);

    expect($seen)->toBe(['forget' => 'after', 'scope' => 'after', 'brand' => 'after'])
        ->and((new BrandCache)->remember('b1', 'menu', fn (): string => 'x', 10))->toBe('after');
});
