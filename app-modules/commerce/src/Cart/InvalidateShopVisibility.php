<?php

declare(strict_types=1);

namespace Konventix\Commerce\Cart;

use Konventix\Commerce\Models\Product;
use Konventix\Platform\Caching\InvalidateBrandCache;

/**
 * Bumps a brand's `BrandCache` version when one of its products is
 * published, unpublished, or a published one is created or deleted — the
 * cached "Shop" nav visibility (`BrandShopCatalogue`) and the guest pages
 * that show it. Any other product write (a price, a description) leaves the
 * brand's cache alone: the nav does not depend on it.
 *
 * Platform's `InvalidateBrandCache::brandChanged()` is the doorway: it bumps
 * after the outermost commit, never before (0.24.0 §4a).
 */
final class InvalidateShopVisibility
{
    public function created(Product $product): void
    {
        if ($product->published_at !== null) {
            $this->bump($product);
        }
    }

    /**
     * `updated`, not `saved`: `wasRecentlyCreated` stays true on an instance
     * for every later save, so it cannot tell a creation from an update.
     */
    public function updated(Product $product): void
    {
        if ($product->wasChanged('published_at')) {
            $this->bump($product);
        }
    }

    public function deleted(Product $product): void
    {
        if ($product->published_at !== null) {
            $this->bump($product);
        }
    }

    private function bump(Product $product): void
    {
        app(InvalidateBrandCache::class)->brandChanged((string) $product->brand_id);
    }
}
