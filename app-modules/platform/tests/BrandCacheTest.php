<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\Cache;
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

    expect(Cache::store(config('cache.brand_store'))->get("brand-cache:b1:v{$version}:dev:k"))->toBe('x');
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
