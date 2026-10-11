<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Orders\UnpaidOrderSelection;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The orders `CancelUncollectedOnSiteOrders` would cancel for one event
 * (#359), read under the write's own capability. Argument `[0]` is the list
 * of brand ULIDs, `[1]` the event ULID.
 *
 * @implements Query<Order>
 */
final class UncollectedOnSiteOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $eventId = (string) ($arguments[1] ?? '');

        return app(UnpaidOrderSelection::class)->uncollectedOnSite(
            app(OrdersQuery::class)->for($actor, $brandIds),
            $eventId,
        );
    }
}
