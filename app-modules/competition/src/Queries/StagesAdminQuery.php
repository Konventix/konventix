<?php

declare(strict_types=1);

namespace Konventix\Competition\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Competition\Concerns\NarrowsToConsoleScope;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The stages of the given brands (argument `[0]`, narrowed to the console
 * scope), behind `competition.view-competitions` (ADR-0015 step 4, R26): the
 * finder of every stage-addressed console endpoint — the desk's draw and
 * clock, the board's plan, call and modal, stage removal. Escapes
 * `BrandScope` (ADR-0029).
 *
 * @implements Query<Stage>
 */
final class StagesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Stage::withoutBrandScope()->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)));
    }
}
