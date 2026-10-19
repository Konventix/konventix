<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Resource;

/**
 * The seat counts of one event's **published** plans, one row per plan, for
 * the Event dashboard's seating card (#92 D3): `plan_id`, `name`,
 * `floor_label`, `places`, `blocked`, `booked` and `held`.
 *
 * A place counts as `blocked` when the operator locked it, else `booked` when
 * a confirmed booking occupies it, else `held` when only a hold does; the
 * rest of `places` is free. The same precedence the plan's occupancy read
 * uses (`PlaceState`). Soft-deleted places are already gone from the default
 * query.
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()`), `[1]`
 * the event ULID. Brand scope is lifted on purpose (the console has no brand)
 * and replaced by the explicit brand list. The brand list is narrowed to the
 * console scope (`NarrowsToConsoleScope`): a hand-crafted call cannot read a
 * brand the caller does not work in.
 *
 * @implements Query<resource>
 */
final class EventPlanSeatsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $requested */
        $requested = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $requested);
        $eventId = (string) ($arguments[1] ?? '');

        return Resource::withoutBrandScope()
            ->join('resource_plans as p', 'p.id', '=', 'resources.plan_id')
            ->whereIn('p.brand_id', $brandIds)
            ->where('p.event_id', $eventId)
            ->whereNotNull('p.published_at')
            ->selectRaw('p.id as plan_id, p.name as name, p.floor_label as floor_label, count(*) as places')
            ->selectRaw('count(*) filter (where resources.blocked) as blocked')
            // Literal SQL on purpose: 'confirmed' and 'held' are the
            // `BookingState` backing values.
            ->selectRaw("count(*) filter (where not resources.blocked and exists (select 1 from resource_bookings b where b.resource_id = resources.id and b.state = 'confirmed')) as booked")
            ->selectRaw("count(*) filter (where not resources.blocked and not exists (select 1 from resource_bookings b where b.resource_id = resources.id and b.state = 'confirmed') and exists (select 1 from resource_bookings b where b.resource_id = resources.id and b.state = 'held')) as held")
            ->groupBy('p.id', 'p.name', 'p.floor_label')
            ->orderBy('p.name')
            ->orderBy('p.id');
    }
}
