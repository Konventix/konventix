<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Authorization;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\Brand;

/**
 * @implements Query<Brand>
 */
final class QueryFixture implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewBrands;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Brand::query();
    }
}
