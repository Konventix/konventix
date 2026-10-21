<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The same categories as {@see ProductCategoriesQuery}, asked with the
 * *write* capability: the finder the save and delete endpoints use, so a
 * person who may only view products is told 403 before any 404 (the shape of
 * {@see ManagedProductsQuery}).
 *
 * @implements Query<ProductCategory>
 */
final class ManagedProductCategoriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(ProductCategoriesQuery::class)->for($actor, ...$arguments);
    }
}
