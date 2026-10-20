<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\StaticPage;

/**
 * The pages a person may write, inside the console scope (step-5 Task 10
 * ruling 1); `[0]` brand ids (`[]` = the whole console scope). On the token
 * API the console scope is the token's.
 *
 * @implements Query<StaticPage>
 */
final class EditableStaticPagesQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageStaticPages;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brands = $this->brandsToRead($actor, $arguments[0] ?? []);

        return StaticPage::withoutBrandScope()
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new StaticPage)->qualifyColumn('brand_id'), $brands));
    }
}
