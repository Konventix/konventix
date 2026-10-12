<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Closure;
use Illuminate\Contracts\Cache\Repository;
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
 * Bound scoped and stateless: no in-process memo outlives the request on an
 * Octane worker, and none lives inside it either — a bump from another
 * process is seen by the very next read.
 */
final class BrandCache
{
    private const string GLOBAL = 'global';

    private const int DEFAULT_TTL_SECONDS = 600;

    /** The version key only expires so an abandoned brand's key goes away. */
    private const int VERSION_TTL_SECONDS = 31_536_000;

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function remember(int|string $brandId, string $key, Closure $callback, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): mixed
    {
        return $this->store()->remember($this->key((string) $brandId, $key), $ttlSeconds, $callback);
    }

    /**
     * For what no single brand owns — the host → brand/operator map — keyed
     * under its own version, which `bumpGlobal()` moves.
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    public function rememberGlobal(string $key, Closure $callback, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): mixed
    {
        return $this->remember(self::GLOBAL, $key, $callback, $ttlSeconds);
    }

    public function bump(int|string $brandId): void
    {
        // Ensure the key exists first: incrementing a missing key starts it
        // at 1, a number a previous generation may already have used.
        $this->version($brandId);

        $this->store()->increment($this->versionKey((string) $brandId));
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
     * two racing requests on one value; the re-read takes the winner's.
     */
    public function version(int|string $brandId): int
    {
        $store = $this->store();
        $versionKey = $this->versionKey((string) $brandId);
        $version = $store->get($versionKey);

        if ($version !== null) {
            return (int) $version;
        }

        $store->add($versionKey, (int) floor(microtime(true) * 1_000_000), self::VERSION_TTL_SECONDS);

        return (int) $store->get($versionKey, 0);
    }

    /**
     * The release is part of every key: during a rolling deploy old and new
     * pods share the store, and a value's shape may differ between them.
     */
    private function key(string $brandId, string $key): string
    {
        $release = (string) config('app.version', 'dev');

        return "brand-cache:{$brandId}:v{$this->version($brandId)}:{$release}:{$key}";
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
