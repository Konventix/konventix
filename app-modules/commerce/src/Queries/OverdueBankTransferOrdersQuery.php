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
 * The orders `CancelOverdueBankTransferOrders` would cancel (#359), read
 * under the write's own capability so the confirmation dialog lists exactly
 * what the run works through. Argument `[0]` is the list of brand ULIDs
 * (`ConsoleScope::brandIds()`).
 *
 * @implements Query<Order>
 */
final class OverdueBankTransferOrdersQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return app(UnpaidOrderSelection::class)->overdueBankTransfer(
            app(OrdersQuery::class)->for($actor, $brandIds),
            $brandIds,
        );
    }
}
