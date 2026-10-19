<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;

/**
 * The plan console's plans (ADR-0015 "Reads", addendum §2.3): the list, the
 * editor's plan, and the finder every plan write goes through — venue,
 * save, validate, publish, unpublish, upload, occupancy, reserve (§5 #4).
 * The navigation entry "Seating plans" names this Query.
 *
 * Argument `[0]`: the brand ULIDs to read (the controller passes the whole
 * console reach and filters by `?brand=` itself), narrowed again to the
 * resolved console scope because a Query is a read's only line of defence.
 * An unknown or foreign id is simply not in the builder, so the console does
 * not confirm that a stranger's plan exists (#451). Escapes `BrandScope`
 * (ADR-0029).
 *
 * @implements Query<Plan>
 */
final class PlansAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePlans;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return Plan::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
