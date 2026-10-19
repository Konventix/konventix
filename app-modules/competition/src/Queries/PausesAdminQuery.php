<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\CompetitionPause;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The board's pauses of the given brands (argument `[0]`, narrowed to the
 * console scope), behind `competition.view-competitions` (ADR-0015 step 4,
 * R26): the finder of the pause editor's save and delete. Escapes
 * `BrandScope` (ADR-0029).
 *
 * @implements Query<CompetitionPause>
 */
final class PausesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return CompetitionPause::withoutBrandScope()->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)));
    }
}
