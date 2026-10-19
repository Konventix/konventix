<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The operator console's view of competitions (ADR-0015 step 4, R26), behind
 * `competition.view-competitions`: the list, the editor, the board's gate,
 * and the finder of every competition-addressed console endpoint. Escapes
 * `BrandScope` (the admin host resolves no brand, ADR-0029) and narrows the
 * given brands to the console scope.
 *
 * Arguments: `[0]` brand ULIDs (an empty list reads nothing), `[1]` the
 * search term over the name.
 *
 * @implements Query<Competition>
 */
final class CompetitionsAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brandIds = $this->withinScope($actor, $this->brandIdsArgument($arguments));
        $search = $arguments[1] ?? null;

        return Competition::withoutBrandScope()
            ->whereIn((new Competition)->qualifyColumn('brand_id'), $brandIds)
            ->when(is_string($search) && $search !== '', fn (Builder $query) => $query->where('name', 'ilike', '%'.$search.'%'));
    }
}
