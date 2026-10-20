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
 * The brands whose theme the console edits: the console scope's brands — the
 * finder of the brand theme pages (step-5 Task 9 ruling 1).
 *
 * @implements Query<Brand>
 */
final class ThemedBrandQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageBrandTheme;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Brand::query()->whereIn('id', app(ConsoleScope::class)->brandIds());
    }
}
