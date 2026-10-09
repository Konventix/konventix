<?php

declare(strict_types=1);

namespace Konventix\Commerce\Cart;

use Konventix\Commerce\Models\Product;
use Konventix\Platform\Shop\ShopCatalogue;

/**
 * Commerce's answer to Platform's `ShopCatalogue` (ADR-0080): a brand's
 * shop has something in it once it has a published product. Explicit brand,
 * no ambient scope — the welcome mail asks from a queued listener, where no
 * host resolved a brand (ADR-0010). Stateless, safe under Octane.
 */
final class BrandShopCatalogue implements ShopCatalogue
{
    public function hasPublishedProducts(string $brandId): bool
    {
        return Product::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->published()
            ->exists();
    }
}
