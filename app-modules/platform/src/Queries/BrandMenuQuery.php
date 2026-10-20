<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * The brand menus' items; the caller narrows to the picked brand with
 * `forBrand()` — the brand itself comes from the console scope's brands, which also bound this read.
 *
 * @implements Query<BrandMenuItem>
 */
final class BrandMenuQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageBrandMenu;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return BrandMenuItem::withoutBrandScope()->whereIn('brand_id', app(ConsoleScope::class)->brandIds());
    }
}
