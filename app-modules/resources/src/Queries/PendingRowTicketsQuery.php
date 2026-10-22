<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\ClaimState;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\ResourceClaim;

/**
 * The organiser's list of open row tickets (#614, D-RES-10, design §8, R8):
 * every row claim of one event whose registration still waits for something
 * that holds its row without a clock — an organiser's approval, an unpaid bank
 * transfer or invoice, or a payment at the entrance (`resource_claims.awaiting`,
 * projected by `Listeners\ProjectRowClaimAwaiting`). A claim leaves the list the
 * moment the money is booked, the application decided, or the registration
 * cancelled (`released`). Nothing here cancels anything: an unpaid deferral ends
 * by an operator's hand from Commerce's lists (ADR-0071 point 7).
 *
 * Oldest first; the reader puts the overdue transfers (a computed state, brand
 * day against `settlement_due_on`) on top. Arguments: `[0]` the list of brand
 * ULIDs, `[1]` the event ULID, narrowed to the console scope like the other
 * console Queries here.
 *
 * @implements Query<ResourceClaim>
 */
final class PendingRowTicketsQuery implements Query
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

        return ResourceClaim::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('event_id', $eventId)
            ->whereNotNull('awaiting')
            ->where('state', '!=', ClaimState::Released->value)
            ->whereNull('amendment_id')
            ->orderBy('awaiting_since')
            ->orderBy('id');
    }
}
