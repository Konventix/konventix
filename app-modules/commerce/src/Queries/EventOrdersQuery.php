<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One event's orders as the Event dashboard's money card reads them (#92):
 * `OrdersQuery`'s rows narrowed to `orders.event_id` (#359). Orders that span
 * several events or hold only products have no event and never appear here.
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()`), `[1]`
 * the event ULID, `[2]` optionally `true` to narrow to the orders waiting for
 * a deferred payment (the awaiting-settlement view's rows).
 *
 * @implements Query<Order>
 */
final class EventOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $eventId = (string) ($arguments[1] ?? '');
        $awaiting = ($arguments[2] ?? false) === true;

        $orders = $awaiting
            ? app(OrdersAwaitingSettlementQuery::class)->for($actor, $brandIds)
            : app(OrdersQuery::class)->for($actor, $brandIds);

        return $orders->where('orders.event_id', $eventId);
    }
}
