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
 * The disciplines the competition form offers (ADR-0015 step 4, R26):
 * name, brand, team size and game flags of the given brands' disciplines,
 * for anyone who sees competitions — the editor renders them read-only for
 * a viewer. Argument `[0]` brand ULIDs, narrowed to the console scope.
 *
 * @implements Query<Discipline>
 */
final class DisciplineChoicesQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return Discipline::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, $this->brandIdsArgument($arguments)))
            ->orderBy('name');
    }
}
