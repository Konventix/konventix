<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\StagePlan;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The stage plans of the given brands (argument `[0]`, narrowed to the console
 * scope), behind `competition.view-competitions` (ADR-0015 step 4, R26): the
 * token API's read of a stage's plan next to the stage itself, through the same
 * console scope as `StagesAdminQuery`. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<StagePlan>
 */
final class StagePlansQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return StagePlan::withoutBrandScope()->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)));
    }
}
