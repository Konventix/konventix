<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Konventix\Content\Models\ContentEntry;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\CacheOutage;
use Konventix\Platform\Caching\GuestPageCache;

/**
 * The evictable cache instance down (0.24.0 final review): the brand cache
 * and the guest page cache fail open instead of answering 500 to every
 * brand request, and say so once.
 */
beforeEach(function (): void {
    CacheOutage::reset();

    // Nothing listens on port 1: the connect is refused at once.
    config([
        'database.redis.cache-outage-test' => [
            'host' => '127.0.0.1',
            'port' => 1,
            'database' => 0,
            'timeout' => 0.5,
            'read_timeout' => 0.5,
            'max_retries' => 0,
        ],
        'cache.stores.cache-outage-test' => [
            'driver' => 'redis',
            'connection' => 'cache-outage-test',
            'lock_connection' => 'cache-outage-test',
        ],
        'cache.brand_store' => 'cache-outage-test',
        'platform.page_cache.enabled' => true,
    ]);

    app()->forgetScopedInstances();
});

afterEach(function (): void {
    // The breaker is per process; the next test file must not inherit it.
    CacheOutage::reset();
});

it('computes brand cache values directly, skips the bump and reports the outage once', function (): void {
    Log::spy();
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function () use ($cache, &$calls): array {
        return $cache->remember('b1', 'menu', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    expect($read())->toBe(['x'])
        ->and($read())->toBe(['x'])
        ->and($calls)->toBe(2)
        ->and($cache->version('b1'))->toBe(0)
        ->and(CacheOutage::isDown())->toBeTrue();

    $cache->bump('b1');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'cache.unavailable'
            && $context['exception'] === RedisException::class
            && $context['operation'] === 'brand-cache.get')
        ->once();
});

it('reports again after the breaker closes, with the failures it suppressed', function (): void {
    Log::spy();

    CacheOutage::attempt('first', fn () => throw new RedisException('Connection refused'), fn () => null);
    CacheOutage::attempt('second', fn () => throw new RedisException('Connection refused'), fn () => null);

    // While the breaker is open nothing is attempted at all.
    expect(CacheOutage::attempt('skipped', fn () => 'attempted', fn () => 'fallback'))->toBe('fallback');

    // Past the breaker but inside the report window: probed, counted, not logged.
    $this->travel(CacheOutage::BACKOFF_SECONDS + 1)->seconds();
    expect(CacheOutage::attempt('probe', fn () => throw new RedisException('Connection refused'), fn () => 'fallback'))->toBe('fallback');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => $message === 'cache.unavailable')->once();

    // Past the report window: logged again, with what it stood for.
    $this->travel(CacheOutage::REPORT_EVERY_SECONDS)->seconds();
    CacheOutage::attempt('later', fn () => throw new RedisException('Connection refused'), fn () => null);
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'cache.unavailable' && $context['operation'] === 'later' && $context['suppressed'] === 1)
        ->once();

    // Reachable again once the breaker has closed.
    $this->travel(CacheOutage::BACKOFF_SECONDS + 1)->seconds();
    expect(CacheOutage::attempt('recovered', fn () => 'attempted', fn () => 'fallback'))->toBe('attempted');
});

it('lets anything but an unreachable backend propagate', function (): void {
    $cache = app(BrandCache::class);

    expect(fn () => CacheOutage::attempt('x', fn () => throw new RuntimeException('boom'), fn () => null))
        ->toThrow(RuntimeException::class, 'boom');

    // The reader's own failure is the reader's, cache or no cache.
    expect(fn () => $cache->remember('b1', 'k', fn () => throw new LogicException('reader')))
        ->toThrow(LogicException::class, 'reader');
});

it('serves brand pages without the page cache while the cache instance is down', function (): void {
    $this->withBrand();
    ContentEntry::factory()->published()->create(['title' => 'Still here']);

    $this->get('/news')->assertOk()->assertSee('Still here')->assertHeaderMissing('X-Page-Cache');
    app()->forgetScopedInstances();
    $this->get('/news')->assertOk()->assertHeaderMissing('X-Page-Cache');
});

it('hands out no fill lock while the cache instance is down', function (): void {
    $pages = app(GuestPageCache::class);

    // The first read finds the instance unreachable and opens the breaker.
    expect($pages->get('page:probe'))->toBeNull()
        ->and(CacheOutage::isDown())->toBeTrue()
        ->and($pages->fillLock('page:probe'))->toBeNull();
});

it('computes scoped values directly and skips scope bumps and forgets while the cache instance is down', function (): void {
    $cache = app(BrandCache::class);
    $calls = 0;
    $read = function () use ($cache, &$calls): array {
        return $cache->rememberIn('b1', 'policies', 'k', function () use (&$calls): array {
            $calls++;

            return ['x'];
        });
    };

    expect($read())->toBe(['x'])
        ->and($read())->toBe(['x'])
        ->and($calls)->toBe(2)
        ->and(CacheOutage::isDown())->toBeTrue();

    $cache->bumpScope('b1', 'policies');
    $cache->forget('b1', 'k');
    expect($cache->scopeVersion('b1', 'policies'))->toBe(0)
        ->and($cache->globalVersion())->toBe(0);
});

it('computes a stale brand cache value directly when its fill lock cannot be asked for', function (): void {
    // Frozen, so a second boundary between a write and its check cannot shift a TTL.
    $this->freezeTime();
    // The values' instance answers; only the lock connection is down — the
    // split a deployment has when `lock_connection` is its own instance.
    $prefix = 'brand-lock-outage-'.bin2hex(random_bytes(4)).':';
    config([
        'cache.stores.brand-lock-outage' => [
            'driver' => 'redis',
            'connection' => 'cache',
            'lock_connection' => 'cache-outage-test',
            'prefix' => $prefix,
        ],
        'cache.brand_store' => 'brand-lock-outage',
    ]);
    app()->forgetScopedInstances();

    try {
        $cache = app(BrandCache::class);
        expect($cache->remember('b1', 'menu', fn (): array => ['old'], 10))->toBe(['old']);

        // Past the TTL on the application clock; Redis still holds the entry.
        $this->travel(11)->seconds();
        $calls = 0;
        $value = $cache->remember('b1', 'menu', function () use (&$calls): array {
            $calls++;

            return ['new'];
        }, 10);

        expect($value)->toBe(['new'])
            ->and($calls)->toBe(1)
            ->and(CacheOutage::isDown())->toBeTrue();
    } finally {
        // The entry expires on its own (TTL + grace, real time); the version
        // key would live a year.
        CacheOutage::reset();
        Cache::store('brand-lock-outage')->forget('brand-cache:v:b1');
    }
});
