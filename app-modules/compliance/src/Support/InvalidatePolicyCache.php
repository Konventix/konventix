<?php

declare(strict_types=1);

namespace Konventix\Compliance\Support;

use Illuminate\Database\Eloquent\Model;
use Konventix\Compliance\Models\Consent;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Models\Brand;

/**
 * Every write to what `BrandPolicies` caches or `OutstandingConsents`
 * memoises (0.24.2 B9, spec principle 7):
 *
 * - Policy, PolicyVersion, PolicyBinding: bump scope `policies` of the row's
 *   brand after commit; every brand for a null-brand (operator-wide) row,
 *   now or before the write.
 * - Consent: request memo only (no cross-request state).
 *
 * The request memo is dropped at once, so the request that wrote sees its
 * own write. Registered as a class-string observer.
 */
final class InvalidatePolicyCache
{
    public function saved(Model $model): void
    {
        $this->invalidate($model, isDelete: false);
    }

    public function deleted(Model $model): void
    {
        $this->invalidate($model, isDelete: true);
    }

    private function invalidate(Model $model, bool $isDelete): void
    {
        app(RequestMemo::class)->forgetPrefix('compliance.');

        if ($model instanceof Consent) {
            return;
        }

        // A no-op save changed nothing structural: no bump.
        if (! $isDelete && ! $model->wasRecentlyCreated && ! $model->wasChanged()) {
            return;
        }

        $original = $model->getRawOriginal();
        $everyBrand = $model->getAttribute('brand_id') === null
            || ($original !== [] && ($original['brand_id'] ?? null) === null);

        $brandIds = $everyBrand
            ? Brand::query()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all()
            : array_values(array_unique(array_filter(
                [$model->getAttribute('brand_id'), $model->getOriginal('brand_id')],
                static fn (mixed $id): bool => is_string($id) && $id !== '',
            )));

        $cache = app(BrandCache::class);

        foreach ($brandIds as $brandId) {
            $cache->bumpScopeAfterCommit($brandId, BrandPolicies::SCOPE);
        }
    }
}
