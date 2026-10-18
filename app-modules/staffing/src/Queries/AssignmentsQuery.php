<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Staffing\Concerns\NarrowsToConsoleScope;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\Assignment;

/**
 * The assignments of the given brands (argument `[0]`: list of brand
 * ULIDs). Assignments carry no `event_id`: the console's finder pins the
 * event through the event's shifts. Escapes `BrandScope` (ADR-0029).
 *
 * @implements Query<Assignment>
 */
final class AssignmentsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRoster;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return Assignment::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
