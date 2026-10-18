<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Closure;
use Konventix\Platform\Caching\BrandCache;

/**
 * The trends cache of the console dashboards (#503, spec "Freshness":
 * trends cached for five minutes). `BrandCache` is per brand, so a card's
 * figures are one entry per brand, `dashboard` scope, keyed by module, card,
 * period and zone; "All brands" puts the per-brand entries side by side,
 * which is also the per-brand breakdown. A brand-version bump evicts them
 * with everything else of the brand.
 *
 * The zone is part of the key: the same brand's 30 days are other days in
 * its own zone (brand picked) than in UTC ("All brands" across zones).
 *
 * `$perBrand` returns plain arrays or scalars and never null — BrandCache
 * stores neither models nor null. `BrandCache` is resolved per call, never
 * held: it is scoped, and an injecting controller outlives the request.
 */
final class DashboardCache
{
    public const int TTL_SECONDS = 300;

    /**
     * @template TValue
     *
     * @param  list<string>  $brandIds
     * @param  Closure(string): TValue  $perBrand
     * @return array<string, TValue>
     */
    public function remember(string $module, string $card, array $brandIds, DashboardPeriod $period, Closure $perBrand): array
    {
        $cache = app(BrandCache::class);
        $values = [];

        foreach ($brandIds as $brandId) {
            $values[$brandId] = $cache->rememberIn(
                $brandId,
                'dashboard',
                "{$module}:{$card}:{$period->key()}:{$period->timezone}",
                fn (): mixed => $perBrand($brandId),
                self::TTL_SECONDS,
            );
        }

        return $values;
    }
}
