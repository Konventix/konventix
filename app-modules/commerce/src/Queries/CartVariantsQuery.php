<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The product variants the cart page and "add to cart" look up by id, on the
 * brand's own host (ordinary `BelongsToBrand` scope — what the controller's
 * `ProductVariant::query()` was). Variants are catalogue data, so there is no
 * payer predicate; the row rule is the brand scope plus, where asked, the
 * published filter that keeps an operator's draft out of every cart.
 *
 * Arguments: `[0]` `list<string> $variantIds`; `[1]` optional
 * `bool $publishedOnly` (default false). The cart page reads without the
 * filter, because a line already in the cart may point at a product since
 * unpublished; "add to cart" reads with it.
 *
 * @implements Query<ProductVariant>
 */
final class CartVariantsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $variantIds */
        $variantIds = array_values($arguments[0] ?? []);
        $publishedOnly = (bool) ($arguments[1] ?? false);

        $query = ProductVariant::query()->whereIn('id', $variantIds);

        if ($publishedOnly) {
            $query->whereHas('product', function (Builder $product): Builder {
                /** @var Builder<Product> $product */
                return $product->published();
            });
        }

        return $query;
    }
}
