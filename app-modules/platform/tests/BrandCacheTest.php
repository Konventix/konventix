<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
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
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function () use ($cache, &$calls): void {
        $cache->remember('b1', 'menu', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    $read();
    $before = $cache->version('b1');

    // An LRU pass drops the version key but not the entry under it: falling
    // back to 0 (or any number used before) would serve that entry again.
    Cache::store(config('cache.brand_store'))->forget('brand-cache:v:b1');

    $read();

    expect($calls)->toBe(2)
        ->and($cache->version('b1'))->toBeGreaterThan(0)->not->toBe($before);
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
