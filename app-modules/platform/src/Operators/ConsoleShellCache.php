<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Closure;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;

/**
 * Display data of the console shell, cached per operator (spec 0.24.2 D20/D21).
 * Uses the operator id as the BrandCache namespace, so an Event write moves
 * one operator's console entries and not the global host map. Never holds
 * authorization: roles, scope membership and reach are read live
 * (principle 6); the callers filter cached lists against the live scope.
 */
final class ConsoleShellCache
{
    private const string SCOPE = 'console';

    private const int TTL_SECONDS = 120;

    public function __construct(private readonly BrandCache $cache) {}

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $operatorId, string $key, Closure $callback): mixed
    {
        return $this->cache->rememberIn($operatorId, self::SCOPE, $key, $callback, self::TTL_SECONDS);
    }

    /**
     * @param  list<string|null>  $operatorIds
     */
    public function bumpOperators(array $operatorIds): void
    {
        $ids = array_values(array_unique(array_filter($operatorIds, static fn (mixed $id): bool => is_string($id) && $id !== '')));

        if ($ids === []) {
            return;
        }

        DB::afterCommit(static function () use ($ids): void {
            $cache = app(BrandCache::class);

            foreach ($ids as $id) {
                $cache->bumpScope($id, self::SCOPE);
            }
        });
    }

    public function bumpForBrand(string $brandId): void
    {
        DB::afterCommit(static function () use ($brandId): void {
            $operatorId = Brand::query()->withoutGlobalScopes()->whereKey($brandId)->value('operator_id');

            if ($operatorId !== null) {
                app(BrandCache::class)->bumpScope((string) $operatorId, self::SCOPE);
            }
        });
    }
}
