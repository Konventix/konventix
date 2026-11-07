<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Data\CommerceEventOpenData;
use Konventix\Commerce\Data\CommerceEventPaidData;
use Konventix\Commerce\Data\CommerceEventReversedData;
use Konventix\Commerce\Data\CommerceEventStatsData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Settlement\ProviderLabels;

/**
 * The money numbers of one event (#92, #744): the console's revenue card and
 * the token API both read this, from the builders of the module's Queries
 * (`EventOrdersQuery`, `EventCreditNotesQuery`, `OrderPaymentsQuery`), so the
 * capability and the brand reach stay in the Queries. It used to sit in the
 * console controller with a `DB::table()` of its own.
 *
 * Only orders Commerce linked to the event (`orders.event_id`, #359) count:
 * multi-event and product-only orders are left out. "Paid" is the gross of
 * every order that was ever paid (`paid` and `refunded`); what went back is the
 * sum of the event's refund credit notes (a cancellation credit note voids an
 * unpaid Rechnung, no money moved), so "paid minus refunded" is what stayed.
 */
final class EventCommerceStats
{
    /**
     * @param  Builder<Order>  $orders  `EventOrdersQuery` for the event
     * @param  Builder<Order>  $openOrders  `EventOrdersQuery` for the event, awaiting settlement
     * @param  Builder<CreditNote>  $creditNotes  `EventCreditNotesQuery` for the event
     * @param  Builder<Payment>  $payments  `OrderPaymentsQuery`
     */
    public function forEvent(Builder $orders, Builder $openOrders, Builder $creditNotes, Builder $payments): CommerceEventStatsData
    {
        /** @var array<string, array{currency: string, gross: string, count: int, refunded: string}> $paid */
        $paid = [];

        $orders->clone()
            ->whereIn('orders.status', [OrderStatus::Paid->value, OrderStatus::Refunded->value])
            ->selectRaw('orders.currency, sum(orders.total_gross) as gross, count(*) as orders_count')
            ->groupBy('orders.currency')
            ->orderBy('orders.currency')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$paid): void {
                $paid[$row->currency] = [
                    'currency' => $row->currency,
                    'gross' => (string) $row->gross,
                    'count' => (int) $row->orders_count,
                    'refunded' => '0.00',
                ];
            });

        $creditNotes
            ->selectRaw('credit_notes.currency, sum(credit_notes.total_gross) as refunded')
            ->groupBy('credit_notes.currency')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$paid): void {
                $paid[$row->currency] ??= ['currency' => $row->currency, 'gross' => '0.00', 'count' => 0, 'refunded' => '0.00'];
                $paid[$row->currency]['refunded'] = (string) $row->refunded;
            });

        $open = $openOrders
            ->select(['orders.id', 'orders.currency', 'orders.total_gross'])
            ->addSelect(['pending_provider' => $payments
                ->clone()
                ->select('payments.provider')
                ->whereColumn('payments.order_id', 'orders.id')
                ->where('payments.status', PaymentStatus::Pending->value)
                ->whereIn('payments.provider', ProviderLabels::deferredProviders())
                ->limit(1)])
            ->get()
            ->groupBy(fn (Order $order): string => $order->getAttribute('pending_provider').'|'.$order->currency)
            ->map(function ($group): CommerceEventOpenData {
                /** @var Order $first */
                $first = $group->first();
                $provider = (string) $first->getAttribute('pending_provider');

                return new CommerceEventOpenData(
                    provider: $provider,
                    providerLabel: ProviderLabels::labelFor($provider),
                    currency: $first->currency,
                    count: $group->count(),
                    gross: (string) $group->reduce(
                        fn (string $sum, Order $order): string => bcadd($sum, (string) $order->total_gross, 2),
                        '0.00',
                    ),
                );
            })
            ->sortKeys()
            ->values()
            ->all();

        // Orders whose payment was reversed and that wait for a person again
        // (the cash desk lists them) but have no pending deferred row, so the
        // awaiting-settlement rows above do not carry them. Their own figure.
        $reversed = $orders->clone()
            ->where('orders.status', OrderStatus::PaymentReversed->value)
            ->notAwaitingDeferredSettlement()
            ->selectRaw('orders.currency, sum(orders.total_gross) as gross, count(*) as orders_count')
            ->groupBy('orders.currency')
            ->orderBy('orders.currency')
            ->toBase()
            ->get()
            ->map(fn (object $row): CommerceEventReversedData => new CommerceEventReversedData(
                currency: $row->currency,
                count: (int) $row->orders_count,
                gross: (string) $row->gross,
            ))
            ->all();

        return new CommerceEventStatsData(
            paid: array_values(array_map(fn (array $row): CommerceEventPaidData => new CommerceEventPaidData(...$row), $paid)),
            open: array_values($open),
            reversed: array_values($reversed),
        );
    }
}
