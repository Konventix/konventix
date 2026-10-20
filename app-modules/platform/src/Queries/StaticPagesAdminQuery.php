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
 * The static page console's list and the editor's finder (step-5 Task 10
 * ruling 1). `[0]` brand ids (`[]` = the whole console scope), `[1]` the
 * search (title, slug).
 *
 * @implements Query<StaticPage>
 */
final class StaticPagesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewStaticPages;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brands = $this->brandsToRead($actor, $arguments[0] ?? []);
        $search = $arguments[1] ?? null;

        return StaticPage::withoutBrandScope()
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new StaticPage)->qualifyColumn('brand_id'), $brands))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';

                $query->where(fn (Builder $inner) => $inner->where('title', 'ilike', $term)->orWhere('slug', 'ilike', $term));
            });
    }
}
