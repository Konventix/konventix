<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One product's variants in display order. Argument `[0]` is the `Product`
 * the console found through {@see ProductsQuery}: its id and brand pin every
 * row. Escapes `BrandScope` deliberately — `Product::variants()` would
 * re-apply the scope the admin host hardens to zero rows and read empty.
 *
 * @implements Query<ProductVariant>
 */
final class ProductVariantsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var Product $product */
        $product = $arguments[0];

        return ProductVariant::withoutBrandScope()
            ->where('brand_id', $product->brand_id)
            ->where('product_id', $product->getKey())
            ->orderBy('position');
    }
}
