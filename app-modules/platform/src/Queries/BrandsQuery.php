<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The brands the token's scope covers.
 *
 * @implements Query<Brand>
 */
final class BrandsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewBrands;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Brand::query()->whereIn('id', app(ConsoleScope::class)->brandIds())->orderBy('slug');
    }
}
