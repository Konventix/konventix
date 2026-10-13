<?php

declare(strict_types=1);

namespace Konventix\Platform\Modules;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Laravel\Pennant\Feature;

/**
 * Every defined Pennant feature of one brand as a `name => bool` map in
 * `BrandCache` (0.24.2 B7), so a request that asks fifteen module and
 * feature questions reads the cache once instead of Pennant's `features`
 * table once per name.
 *
 * Invalidated by the brand's version: `InvalidateBrandCache` bumps it after
 * commit on every Pennant write for the brand or for everyone. "Active" is
 * Pennant's own rule (`!== false`). A name the map was built without (a
 * feature defined after it was cached) is asked of Pennant directly.
 *
 * Bound scoped: the memo below is keyed by the brand's version, so a write in
 * this request is seen by this request.
 */
final class BrandFeatures
{
    /** @var array<string, array<string, bool>> */
    private array $maps = [];

    public function __construct(private readonly BrandCache $cache) {}

    public function active(Brand $brand, string $feature): bool
    {
        return $this->map($brand)[$feature] ?? Feature::for($brand)->active($feature);
    }

    /**
     * @return array<string, bool>
     */
    public function map(Brand $brand): array
    {
        $brandId = (string) $brand->getKey();

        if ($brandId === '') {
            return $this->compute($brand);
        }

        $memoKey = $brandId.':'.$this->cache->version($brandId);

        /** @var array<string, bool> */
        return $this->maps[$memoKey] ??= $this->cache->remember($brandId, 'feature-map', fn (): array => $this->compute($brand));
    }

    /**
     * @return array<string, bool>
     */
    private function compute(Brand $brand): array
    {
        $map = [];

        foreach (Feature::for($brand)->all() as $name => $value) {
            $map[(string) $name] = $value !== false;
        }

        return $map;
    }
}
