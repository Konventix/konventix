<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Discipline;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The discipline console's list and the finder of its edit and save, behind
 * `competition.manage-disciplines` — the capability every discipline route
 * has always needed (ADR-0015 step 4, R26). Escapes `BrandScope`.
 *
 * Arguments: `[0]` brand ULIDs (narrowed to the console scope; an empty
 * list reads nothing), `[1]` the search term over the name.
 *
 * @implements Query<Discipline>
 */
final class DisciplinesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageDisciplines;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $search = $arguments[1] ?? null;

        return Discipline::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)))
            ->when(is_string($search) && $search !== '', fn (Builder $query) => $query->where('name', 'ilike', '%'.$search.'%'));
    }
}
