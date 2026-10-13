<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The brand and operator rows every request starts from (0.24.2 B8), cached
 * as raw attribute arrays and rehydrated with `newFromBuilder()` — never as
 * models, which a cache hit would hand back as `__PHP_Incomplete_Class`.
 *
 * `brand()` also sets the brand's `operator` relation from the cached operator
 * row, so every `$brand->operator` of the request (OperatorSettings,
 * OperatorPresence, BrandOperatorPreferences) is already loaded.
 *
 * Secrets stay out of the cache (spec principle 6), not even encrypted:
 * `Brand.reverb_app_secret` is dropped from the cached attributes, so a brand
 * rehydrated here does not carry the column at all. `BrandBroadcasting` reads
 * it from the database, once per request, when it needs it. A hydrated brand
 * is safe to `save()`: Eloquent writes only dirty columns, and a column that
 * was never loaded is not dirty. `Operator` has no secret column.
 *
 * Every call returns a fresh model; only the attribute array is memoised for
 * the request, under the cache versions it was read at, so a write earlier in
 * the same request (a bump) is seen.
 *
 * Invalidation: Brand saves bump the brand and the global version
 * (`InvalidateBrandCache`); any Operator column change bumps the global
 * version, which the operator row lives under.
 */
final class CachedRows
{
    private const int HIT_TTL_SECONDS = 600;

    private const int MISS_TTL_SECONDS = 30;

    /** Columns that never enter the cache. */
    private const array SECRET_COLUMNS = ['reverb_app_secret'];

    public function __construct(
        private readonly BrandCache $cache,
        private readonly RequestMemo $memo,
    ) {}

    public function brand(string $id): ?Brand
    {
        $version = $this->cache->version($id);

        /** @var array<string, mixed>|null $attributes */
        $attributes = $this->memo->remember("row:brand:{$id}:{$version}", fn (): ?array => $this->brandAttributes($id));

        if ($attributes === null) {
            return null;
        }

        /** @var Brand $brand */
        $brand = (new Brand)->newFromBuilder($attributes);

        $operatorId = $brand->operator_id;
        $brand->setRelation('operator', $operatorId === null ? null : $this->operator((string) $operatorId));

        return $brand;
    }

    public function operator(string $id): ?Operator
    {
        $version = $this->cache->globalVersion();

        /** @var array<string, mixed>|null $attributes */
        $attributes = $this->memo->remember("row:operator:{$id}:{$version}", function () use ($id): ?array {
            /** @var array{row: array<string, mixed>|null} $cached */
            $cached = $this->cache->rememberGlobal(
                "row:operator:{$id}",
                static fn (): array => ['row' => Operator::query()->find($id)?->getAttributes()],
                static fn (array $value): int => $value['row'] === null ? self::MISS_TTL_SECONDS : self::HIT_TTL_SECONDS,
            );

            return $cached['row'];
        });

        return $attributes === null ? null : (new Operator)->newFromBuilder($attributes);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function brandAttributes(string $id): ?array
    {
        /** @var array{row: array<string, mixed>|null} $cached */
        $cached = $this->cache->remember(
            $id,
            'row:brand',
            static function () use ($id): array {
                $brand = Brand::query()->find($id);

                return ['row' => $brand === null ? null : array_diff_key($brand->getAttributes(), array_flip(self::SECRET_COLUMNS))];
            },
            static fn (array $value): int => $value['row'] === null ? self::MISS_TTL_SECONDS : self::HIT_TTL_SECONDS,
        );

        return $cached['row'];
    }
}
