<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Closure;
use Illuminate\Cache\RedisStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;

/**
 * Per-brand cache for the data every request needs (spec 0.24.0 §4a): host
 * lookups, identity, menu, footer, theme options and navigation flags.
 *
 * Every key carries a per-brand version, so one bump after a write
 * invalidates everything cached for that brand at once — and, through
 * `version()`, the guest page cache's key too (Task 5). Lives on the
 * `cache.brand_store` store, the evictable instance: every value is
 * rebuildable, and the TTL is only a safety net behind the bumps
 * (`BrandCacheInvalidation` says which writes bump).
 *
 * Values are plain arrays and scalars, never Eloquent models or Data objects:
 * a hit is unserialized through `cache.serializable_classes`, and a model
 * would come back as `__PHP_Incomplete_Class` (.ai/rules/config.md). A value
 * of `null` is never stored (`remember()` treats it as a miss), so a reader
 * whose answer may be "nothing" wraps it.
 *
 * Bound scoped (PlatformServiceProvider), so the one piece of state it keeps
 * — each brand's version, memoised for the rest of the request — never
 * outlives the request on an Octane worker. A warm request reads each
 * version key once instead of once per cached reader; a bump from another
 * process is seen by the next request, and a bump in this one updates the
 * memo, so the request that wrote sees its own write.
 *
 * Fails open ({@see CacheOutage}): with the cache instance unreachable a
 * reader computes its value directly, nothing is stored, a bump is skipped
 * and logged, and `version()` answers 0 without remembering it. A bump lost
 * that way can leave an instance that kept its data serving the old entries
 * until their TTL once it is reachable again.
 */
final class BrandCache
{
    private const string GLOBAL = 'global';

    private const int DEFAULT_TTL_SECONDS = 600;

    /** The version key only expires so an abandoned brand's key goes away. */
    private const int VERSION_TTL_SECONDS = 31_536_000;

    /**
     * "Start the generation if the key is gone, then increment", as one
     * step: between a separate read and INCR an LRU pass could drop the key,
     * and INCR would restart it at 1 — a number an earlier generation may
     * have used, whose entries may still be cached.
     */
    private const string BUMP_SCRIPT = <<<'LUA'
        if redis.call('exists', KEYS[1]) == 0 then
            redis.call('set', KEYS[1], ARGV[1], 'EX', ARGV[2])
        end
        return redis.call('incr', KEYS[1])
        LUA;

    /** @var array<string, int> this request's versions, by brand id */
    private array $versions = [];

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @param  int|Closure(TValue): int  $ttlSeconds  a closure picks the TTL from the computed value
     * @return TValue
     */
    public function remember(int|string $brandId, string $key, Closure $callback, int|Closure $ttlSeconds = self::DEFAULT_TTL_SECONDS): mixed
    {
        $store = $this->store();
        $cacheKey = null;

        $value = CacheOutage::attempt('brand-cache.get', function () use ($store, $brandId, $key, &$cacheKey): mixed {
            $cacheKey = $this->key((string) $brandId, $key);

            return $store->get($cacheKey);
        }, static fn (): mixed => null);

        if ($value !== null) {
            return $value;
        }

        $value = $callback();

        if ($cacheKey !== null && $value !== null) {
            $ttl = $ttlSeconds instanceof Closure ? $ttlSeconds($value) : $ttlSeconds;
            CacheOutage::attempt('brand-cache.put', static fn (): bool => $store->put($cacheKey, $value, $ttl), static fn (): bool => false);
        }

        return $value;
    }

    /**
     * For what no single brand owns — the host → brand/operator map — keyed
     * under its own version, which `bumpGlobal()` moves.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @param  int|Closure(TValue): int  $ttlSeconds  a closure picks the TTL from the computed value
     * @return TValue
     */
    public function rememberGlobal(string $key, Closure $callback, int|Closure $ttlSeconds = self::DEFAULT_TTL_SECONDS): mixed
    {
        return $this->remember(self::GLOBAL, $key, $callback, $ttlSeconds);
    }

    public function bump(int|string $brandId): void
    {
        $brandId = (string) $brandId;

        CacheOutage::attempt('brand-cache.bump', function () use ($brandId): void {
            $this->bumpVersion($brandId);
        }, function () use ($brandId): void {
            unset($this->versions[$brandId]);
        });
    }

    private function bumpVersion(string $brandId): void
    {
        $store = $this->store();
        $versionKey = $this->versionKey($brandId);
        $backend = $store->getStore();

        if ($backend instanceof RedisStore) {
            $connection = $backend->connection();
            $arguments = [$backend->getPrefix().$versionKey, $this->freshGeneration(), self::VERSION_TTL_SECONDS];

            // phpredis takes `eval(script, args, numKeys)`; Laravel's
            // connection wraps it in the Predis order, as `RedisStore::add()`
            // relies on.
            $version = $connection instanceof PhpRedisConnection
                ? $connection->eval(self::BUMP_SCRIPT, 1, ...$arguments)
                : $connection->command('eval', [self::BUMP_SCRIPT, 1, ...$arguments]);
        } else {
            // Stores without scripting (the suite's array store) cannot lose
            // a key to eviction between the two calls.
            unset($this->versions[$brandId]);
            $this->storedVersion($brandId);
            $version = $store->increment($versionKey);
        }

        if (is_numeric($version)) {
            $this->versions[$brandId] = (int) $version;
        } else {
            unset($this->versions[$brandId]);
        }
    }

    public function bumpGlobal(): void
    {
        $this->bump(self::GLOBAL);
    }

    /**
     * The brand's current version. A missing key — never written, or dropped
     * by the instance's LRU eviction — starts a fresh generation from the
     * clock in microseconds rather than from 0: an evicted version must never
     * fall back to a number whose entries may still be cached. `add` keeps
     * two racing requests on one value; the re-read takes the winner's, and
     * if the key is gone again by then this request keeps its own candidate —
     * never 0. With the cache unreachable it answers 0 and remembers nothing
     * (nothing is stored under it either, {@see CacheOutage}).
     */
    public function version(int|string $brandId): int
    {
        $brandId = (string) $brandId;

        if (isset($this->versions[$brandId])) {
            return $this->versions[$brandId];
        }

        return CacheOutage::attempt('brand-cache.version', fn (): int => $this->storedVersion($brandId), static fn (): int => 0);
    }

    private function storedVersion(string $brandId): int
    {
        if (isset($this->versions[$brandId])) {
            return $this->versions[$brandId];
        }

        $store = $this->store();
        $versionKey = $this->versionKey($brandId);
        $version = $store->get($versionKey);

        if ($version === null) {
            $candidate = $this->freshGeneration();
            $store->add($versionKey, $candidate, self::VERSION_TTL_SECONDS);
            $version = $store->get($versionKey) ?? $candidate;
        }

        return $this->versions[$brandId] = (int) $version;
    }

    private function freshGeneration(): int
    {
        return (int) floor(microtime(true) * 1_000_000);
    }

    /**
     * The release is part of every key: during a rolling deploy old and new
     * pods share the store, and a value's shape may differ between them.
     */
    private function key(string $brandId, string $key): string
    {
        $release = (string) (config('app.version') ?: 'dev');

        return "brand-cache:{$brandId}:v{$this->storedVersion($brandId)}:{$release}:{$key}";
    }

    private function versionKey(string $brandId): string
    {
        return "brand-cache:v:{$brandId}";
    }

    private function store(): Repository
    {
        return Cache::store((string) config('cache.brand_store'));
    }
}
