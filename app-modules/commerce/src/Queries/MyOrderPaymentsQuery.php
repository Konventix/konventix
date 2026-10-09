<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The payment attempts of one of the payer's own orders (argument `[0]`: the
 * `Order` the page resolved through `MyOrderQuery`). The order must still be
 * the actor's: a `Payment` is reachable only through an order `MyOrdersQuery`
 * returns. The callers order and narrow it (latest attempt, any succeeded).
 *
 * @implements Query<Payment>
 */
final class MyOrderPaymentsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $order = $arguments[0] ?? null;

        if (! $order instanceof Order) {
            return Payment::query()->whereRaw('1 = 0');
        }

        return Payment::query()
            ->where('order_id', $order->getKey())
            ->whereIn('order_id', app(MyOrdersQuery::class)->for($actor)->select('id'));
    }
}
