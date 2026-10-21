<?php

declare(strict_types=1);

namespace Konventix\Commerce\Cart;

use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Models\ProductVariant;

/**
 * Bumps the brand's `shop` scope when what `ShopProductCache` stores
 * changes: any product write, any category write (F5a — the heading, its
 * order, its description and its default deadline are part of the page), any
 * variant write except the stock counters
 * ("Volatile numbers never bump", spec principle 5 — a sale is one
 * `stock_consumed` write and must not evict the shop). A save that changed
 * nothing bumps nothing. Operator tax elections arrive through
 * `InvalidateBrandCache` (brand bump).
 */
final class InvalidateShopCatalogue
{
    /** Columns the shop reads live, so a write touching only these keeps the cache. */
    private const array LIVE_ONLY = ['stock_capacity', 'stock_consumed', 'updated_at'];

    /**
     * An insert never syncs changes (`getChanges()` stays empty in `saved`)
     * and `wasRecentlyCreated` stays true on the instance for every later
     * save, so creation is its own event.
     */
    public function created(Product|ProductCategory|ProductVariant $model): void
    {
        ShopProductCache::bumpAfterCommit((string) $model->brand_id);
    }

    public function saved(Product|ProductCategory|ProductVariant $model): void
    {
        $changes = $model->getChanges();

        if ($changes === [] || ($model instanceof ProductVariant && array_diff(array_keys($changes), self::LIVE_ONLY) === [])) {
            return;
        }

        ShopProductCache::bumpAfterCommit((string) $model->brand_id);
    }

    public function deleted(Product|ProductCategory|ProductVariant $model): void
    {
        ShopProductCache::bumpAfterCommit((string) $model->brand_id);
    }
}
