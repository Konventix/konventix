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
 * The brands whose media storage the console configures (operator-only
 * capability): the console scope's brands — the list and the finder of the
 * edit and update endpoints (step-5 Task 8 ruling 1).
 *
 * @implements Query<Brand>
 */
final class StorageBrandsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageStorageSettings;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Brand::query()->whereIn('id', app(ConsoleScope::class)->brandIds())->orderBy('name');
    }
}
