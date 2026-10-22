<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceAdmission;
use Konventix\Resources\Support\UnseatedTickets;

/**
 * The dashboard's count of row tickets without a seat (#614, D-RES-13, design
 * §8): one grouped row per event whose window has not ended and that has such
 * tickets — `brand_id`, `event_id`, `event_name`, `starts_at`, `ends_at`,
 * `unpicked` and `oldest_at` (the oldest ticket's creation) — ordered by the
 * event's start. It is `UnpickedRowHoldersQuery`'s definition (a live ticket of
 * a claim that holds its row and has no seat bound, `UnseatedTickets`)
 * repeated, because a grouped read cannot reuse that builder. The inner join to
 * `resource_event_windows` gives the event's name and end without importing
 * Event and drops a ticket without a window.
 *
 * Arguments: `[0]` the list of brand ULIDs, narrowed to the console scope (a
 * Query is the only line of defence of a read). Brand scope is lifted on
 * purpose and replaced by that list.
 *
 * @implements Query<ResourceAdmission>
 */
final class UnpickedRowHoldersOverviewQuery implements Query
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

        return UnseatedTickets::constrain(ResourceAdmission::withoutBrandScope()
            ->join('resource_claims as c', function (JoinClause $join): void {
                $join->on('c.brand_id', '=', 'resource_admissions.brand_id')
                    ->on('c.registration_id', '=', 'resource_admissions.registration_id');
            })
            ->join('resource_event_windows as w', function (JoinClause $join): void {
                $join->on('w.brand_id', '=', 'c.brand_id')->on('w.event_id', '=', 'c.event_id');
            })
            ->whereIn('resource_admissions.brand_id', $brandIds)
            ->where('w.ends_at', '>', now())
            ->where('c.state', ClaimState::Placed->value)
            ->whereNull('c.amendment_id')
            ->whereNotNull('c.row_seats_min')
            ->whereNotNull('c.seat_row_id'))
            ->selectRaw('w.brand_id as brand_id, w.event_id as event_id, w.name as event_name, w.starts_at as starts_at, w.ends_at as ends_at')
            ->selectRaw('count(*) as unpicked, min(resource_admissions.created_at) as oldest_at')
            ->groupBy('w.brand_id', 'w.event_id', 'w.name', 'w.starts_at', 'w.ends_at')
            ->orderBy('w.starts_at')
            ->orderBy('w.event_id');
    }
}
