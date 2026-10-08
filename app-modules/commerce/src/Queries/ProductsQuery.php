<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Product;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The products of the given brands (argument `[0]`: list of brand ULIDs — the
 * console passes `ConsoleScope::brandIds()`). The brand list *is* the row
 * authorization (ADR-0015 "Reads"); an empty list reads nothing. Escapes
 * `BrandScope`: the admin host hardens it to zero rows (ADR-0029). The list
 * and the edit page read through here.
 *
 * @implements Query<Product>
 */
final class ProductsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Product::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
