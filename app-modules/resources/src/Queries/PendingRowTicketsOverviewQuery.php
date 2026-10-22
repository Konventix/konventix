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
use Konventix\Resources\Enums\RowAwaiting;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The dashboard's count of overdue bank transfers of row tickets (#614, design
 * §8, R8): the unpaid transfers whose due day the list of pending row tickets
 * marks overdue, per event whose window has not ended and per due day —
 * `brand_id`, `event_id`, `event_name`, `starts_at`, `ends_at`, `due_on` and
 * `claims`. "Overdue" is a computed state (ADR-0071 point 7): the due day
 * against the brand's own today, which a grouped SQL read cannot know, so
 * `ResourcesAttention` keeps the days before it and sums the rest. Only
 * transfers have a due day; an application, the entrance and an invoice never
 * make this line.
 *
 * Arguments: `[0]` the list of brand ULIDs, narrowed to the console scope. The
 * inner join to `resource_event_windows` drops a claim without a window and one
 * whose event has ended.
 *
 * @implements Query<ResourceClaim>
 */
final class PendingRowTicketsOverviewQuery implements Query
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

        return ResourceClaim::withoutBrandScope()
            ->join('resource_event_windows as w', function (JoinClause $join): void {
                $join->on('w.brand_id', '=', 'resource_claims.brand_id')
                    ->on('w.event_id', '=', 'resource_claims.event_id');
            })
            ->whereIn('resource_claims.brand_id', $brandIds)
            ->where('w.ends_at', '>', now())
            ->where('resource_claims.awaiting', RowAwaiting::BankTransfer->value)
            ->whereNotNull('resource_claims.settlement_due_on')
            ->where('resource_claims.state', '!=', ClaimState::Released->value)
            ->whereNull('resource_claims.amendment_id')
            ->selectRaw('resource_claims.brand_id as brand_id, resource_claims.event_id as event_id, w.name as event_name, w.starts_at as starts_at, w.ends_at as ends_at')
            ->selectRaw('resource_claims.settlement_due_on as due_on, count(*) as claims')
            ->groupBy('resource_claims.brand_id', 'resource_claims.event_id', 'w.name', 'w.starts_at', 'w.ends_at', 'resource_claims.settlement_due_on')
            ->orderBy('w.starts_at')
            ->orderBy('resource_claims.event_id')
            ->orderBy('resource_claims.settlement_due_on');
    }
}
