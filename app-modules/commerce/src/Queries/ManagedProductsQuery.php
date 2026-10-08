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
 * The same products as {@see ProductsQuery}, asked with the *write*
 * capability: the finder the save and delete endpoints use, so a person who
 * may only view products is told 403 before any 404, exactly as
 * `Gate::authorize(ManageProducts)` answered before the conversion.
 *
 * @implements Query<Product>
 */
final class ManagedProductsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(ProductsQuery::class)->for($actor, ...$arguments);
    }
}
