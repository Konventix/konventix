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
 * The plans of the organiser's plan view (D-RES-04): the same rows as
 * `PlansAdminQuery`, for the capability to *look* — `view-resources`, which
 * the Resource Desk role holds, not the `manage-plans` of the editor. The
 * page, its beamer variant, the live occupancy and the saved views find
 * their plan here; nothing it returns is written through this Query.
 *
 * Argument `[0]`: the brand ULIDs to read, narrowed to the resolved console
 * scope (`NarrowsToConsoleScope`) — a stranger's plan is not in the builder,
 * so the console does not confirm that it exists (#451). The page keeps to
 * published plans itself: a draft has no occupancy to show. Escapes
 * `BrandScope` (ADR-0029). The navigation entry "Seat plan" names this Query.
 *
 * @implements Query<Plan>
 */
final class PlansViewQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return Plan::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
