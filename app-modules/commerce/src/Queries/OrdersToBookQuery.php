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
 * The orders a person may book a payment on or cancel for an unpaid
 * reversal: `OrdersQuery`'s rows under the write's own capability
 * (`BookManualPayment`), because the console asked that capability, not
 * `ViewOrders`, before it looked the order up. The 403 stays ahead of any 404.
 *
 * Argument `[0]` is the list of brand ULIDs (the console passes
 * `ConsoleScope::brandIds()`): the list is the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope` because the
 * admin host resolves no brand (ADR-0029).
 *
 * @implements Query<Order>
 */
final class OrdersToBookQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::BookManualPayment;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(OrdersQuery::class)->for($actor, ...$arguments);
    }
}
