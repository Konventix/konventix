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
 * The competitions of the console scope's brands (argument `[0]`) for the
 * "Competition prizes" block editor, for anyone who may see competitions.
 *
 * The brands are narrowed to the console scope (ADR-0015 step 4, R26); callers
 * pass what they passed before, so nothing visible changes.
 *
 * @implements Query<Competition>
 */
final class BrandCompetitionsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Competition::withoutBrandScope()->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)));
    }
}
