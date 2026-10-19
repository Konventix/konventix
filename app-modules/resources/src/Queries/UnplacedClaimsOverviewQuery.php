<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The dashboard's "claims without a place" overview (#524): one grouped row
 * per event whose window has not ended and that has seat claims still needing
 * an orga's hand — `brand_id`, `event_id`, `event_name`, `starts_at`,
 * `ends_at`, `claims` (rows, as the unplaced page lists them) and `oldest_at`
 * — ordered by the event's start.
 *
 * "Without a place" is `UnplacedClaimsQuery`'s definition, repeated here on
 * purpose (a grouped read cannot reuse its builder): state `unplaced`, or
 * `placed` holding fewer occupying bookings than `quantity`. The inner join to
 * `resource_event_windows` (unique `(brand_id, event_id)`) gives the event
 * name and the end without importing Event, and drops a claim without a window
 * — the page the dashboard links to answers 404 for those.
 *
 * Arguments: `[0]` the list of brand ULIDs, narrowed to the console scope (a
 * Query is the only line of defence of a read). Brand scope is lifted on
 * purpose and replaced by that list.
 *
 * @implements Query<ResourceClaim>
 */
final class UnplacedClaimsOverviewQuery implements Query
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
        $occupying = BookingState::occupyingValues();
        $marks = implode(',', array_fill(0, count($occupying), '?'));

        return ResourceClaim::withoutBrandScope()
            ->join('resource_event_windows as w', function (JoinClause $join): void {
                $join->on('w.brand_id', '=', 'resource_claims.brand_id')
                    ->on('w.event_id', '=', 'resource_claims.event_id');
            })
            ->whereIn('resource_claims.brand_id', $brandIds)
            ->where('w.ends_at', '>', now())
            ->where(function (Builder $query) use ($occupying, $marks): void {
                $query->where('resource_claims.state', ClaimState::Unplaced->value)
                    ->orWhere(function (Builder $partial) use ($occupying, $marks): void {
                        $partial->where('resource_claims.state', ClaimState::Placed->value)
                            ->whereRaw(
                                "(select count(*) from resource_bookings b where b.claim_id = resource_claims.id and b.state in ({$marks})) < resource_claims.quantity",
                                $occupying,
                            );
                    });
            })
            ->selectRaw('resource_claims.brand_id, resource_claims.event_id, w.name as event_name, w.starts_at as starts_at, w.ends_at as ends_at')
            ->selectRaw('count(*) as claims, min(resource_claims.created_at) as oldest_at')
            ->groupBy('resource_claims.brand_id', 'resource_claims.event_id', 'w.name', 'w.starts_at', 'w.ends_at')
            ->orderBy('w.starts_at')
            ->orderBy('resource_claims.event_id');
    }
}
