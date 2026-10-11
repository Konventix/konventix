<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Payment;

/**
 * Per-order figures the orders console shows, computed by the model statics
 * on the console Query's already-scoped builder. The console controller
 * reaches them through here because ADR-0015 keeps `Model::` out of
 * controllers; the SQL itself lives only on the models, so the console, the
 * refund resolution and the bookkeeping export cannot drift apart.
 */
final class OrderConsoleFigures
{
    /**
     * Which provider settled each order, keyed by order id (ADR-0046).
     *
     * @param  Builder<Payment>  $payments  `OrderPaymentsQuery`'s builder
     * @param  iterable<string>  $orderIds
     * @return Collection<string, string>
     */
    public static function providerByOrder(Builder $payments, iterable $orderIds): Collection
    {
        return Payment::latestProviderByOrder($orderIds, $payments);
    }

    /**
     * The booked method of each order's settling payment (#359), keyed by
     * order id; orders without one are absent.
     *
     * @param  Builder<Payment>  $payments  `OrderPaymentsQuery`'s builder
     * @param  iterable<string>  $orderIds
     * @return Collection<string, PaymentMethod>
     */
    public static function methodByOrder(Builder $payments, iterable $orderIds): Collection
    {
        return Payment::latestMethodByOrder($orderIds, $payments);
    }

    /**
     * Units already credited per order line, keyed by `order_line_id`.
     *
     * @param  Builder<CreditNoteLine>  $creditedLines  `OrderCreditedLinesQuery`'s builder
     * @param  list<string>  $orderLineIds
     * @return array<string, int>
     */
    public static function creditedQuantities(Builder $creditedLines, string $brandId, array $orderLineIds): array
    {
        return CreditNoteLine::creditedQuantitiesFor($brandId, $orderLineIds, $creditedLines);
    }
}
