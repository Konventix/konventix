<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * What a brand-host request needs from the operator behind the brand — its
 * language and its date and time conventions — without loading the operator
 * row (0.24.0 spec §4a: a guest request reads at most the brand before the
 * controller).
 *
 * Cached per brand in `BrandCache`; `InvalidateBrandCache` bumps every brand
 * of an operator when one of these columns changes, and a brand's own save
 * (a new `operator_id` among them) bumps the brand. A brand without an
 * operator caches nulls, which every reader already treats as "the operator
 * said nothing".
 *
 * Bound scoped and resolved at call time (`LocaleResolver` is a singleton
 * and must not capture it): a request asks three times — the request locale,
 * the shared locale, the date conventions — and the answer is memoised under
 * the brand's current cache version, so a bump in this request is still seen
 * by this request.
 */
final class BrandOperatorPreferences
{
    /** @var array<string, array{locale: string|null, date_format: string|null, time_format: string|null}> */
    private array $memo = [];

    /**
     * @return array{locale: string|null, date_format: string|null, time_format: string|null}
     */
    public function forBrand(Brand $brand): array
    {
        // Already in memory (a console page that loaded it, a test that set
        // it): no reason to ask the cache.
        if ($brand->relationLoaded('operator')) {
            return $this->of($brand->getRelation('operator'));
        }

        if ($brand->operator_id === null) {
            return $this->of(null);
        }

        $operatorId = (string) $brand->operator_id;
        $brandId = (string) $brand->getKey();
        $cache = app(BrandCache::class);
        $memoKey = "{$brandId}:{$cache->version($brandId)}:{$operatorId}";

        /** @var array{locale: string|null, date_format: string|null, time_format: string|null} */
        return $this->memo[$memoKey] ??= $cache->remember(
            $brandId,
            "operator-preferences:{$operatorId}",
            fn (): array => $this->of(Operator::query()->whereKey($operatorId)->first(['id', 'locale', 'date_format', 'time_format'])),
        );
    }

    /**
     * @return array{locale: string|null, date_format: string|null, time_format: string|null}
     */
    private function of(mixed $operator): array
    {
        if (! $operator instanceof Operator) {
            return ['locale' => null, 'date_format' => null, 'time_format' => null];
        }

        return [
            'locale' => $operator->locale,
            'date_format' => $operator->date_format,
            'time_format' => $operator->time_format,
        ];
    }
}
