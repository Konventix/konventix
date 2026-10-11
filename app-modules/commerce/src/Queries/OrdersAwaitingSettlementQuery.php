<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The orders waiting for a person to book their money (#359): `OrdersQuery`'s
 * rows that hold a pending payment on a deferred provider (ADR-0071), the
 * console's "awaiting settlement" view. Reading is `ViewOrders`; the actions
 * on the rows carry their own capability.
 *
 * Argument `[0]` is the list of brand ULIDs (`ConsoleScope::brandIds()`),
 * argument `[1]` an optional provider key (`bank_transfer` / `on_site`) that
 * narrows to orders whose pending deferred row is on that provider. Any other
 * provider key reads nothing rather than everything.
 *
 * @implements Query<Order>
 */
final class OrdersAwaitingSettlementQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewOrders;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $provider = $arguments[1] ?? null;

        $orders = app(OrdersQuery::class)->for($actor, ...$arguments)->awaitingDeferredSettlement()
            // A stale pending row on a cancelled or paid order is not
            // waiting for anyone: only an order that can still be settled lists.
            ->whereIn('orders.status', [OrderStatus::Pending->value, OrderStatus::PaymentReversed->value]);

        if (! is_string($provider)) {
            return $orders;
        }

        return in_array($provider, SettlementAccount::DEFERRED_PROVIDERS, true)
            ? $orders->whereExists(
                fn ($payments) => Order::pendingDeferredPaymentExists()($payments)->where('payments.provider', $provider),
            )
            : $orders->whereRaw('1 = 0');
    }
}
