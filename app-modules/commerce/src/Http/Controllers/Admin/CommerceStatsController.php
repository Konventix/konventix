<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\CancelUncollectedOnSiteOrders;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Queries\EventCreditNotesQuery;
use Konventix\Commerce\Queries\EventOrdersQuery;
use Konventix\Commerce\Queries\PickupOrdersQuery;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the money numbers of one event (#92), consumed by the
 * `commerce/EventRevenueCard` component Commerce registers in Event's
 * `event.admin.dashboard` slot (ADR-0004: the card fetches its own data).
 *
 * Read through `EventOrdersQuery` / `EventCreditNotesQuery` (`ViewOrders`,
 * ADR-0015), inside the console's brands, so an event of another brand reads
 * as no orders. Only orders Commerce linked to the event (`orders.event_id`,
 * #359) count: multi-event and product-only orders are left out.
 *
 * Money is never added across currencies: every figure is grouped per
 * currency. "Paid" is the gross of every order that was ever paid (`paid` and
 * `refunded`); what went back is the sum of the event's refund credit notes
 * (a cancellation credit note voids an unpaid Rechnung, no money moved), so
 * "paid minus refunded" is what stayed.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CommerceStatsController
{
    public function __invoke(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): JsonResponse
    {
        $brandIds = $scope->brandIds();

        $orders = $dispatcher->query(EventOrdersQuery::class, $brandIds, $event);
        $canHandOver = $dispatcher->canQuery(PickupOrdersQuery::class);

        /** @var array<string, array{currency: string, gross: numeric-string, count: int, refunded: numeric-string}> $paid */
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

        $dispatcher->query(EventCreditNotesQuery::class, $brandIds, $event)
            ->selectRaw('credit_notes.currency, sum(credit_notes.total_gross) as refunded')
            ->groupBy('credit_notes.currency')
            ->toBase()
            ->get()
            ->each(function (object $row) use (&$paid): void {
                $paid[$row->currency] ??= ['currency' => $row->currency, 'gross' => '0.00', 'count' => 0, 'refunded' => '0.00'];
                $paid[$row->currency]['refunded'] = (string) $row->refunded;
            });

        $open = $dispatcher->query(EventOrdersQuery::class, $brandIds, $event, true)
            ->select(['orders.id', 'orders.currency', 'orders.total_gross'])
            ->addSelect(['pending_provider' => DB::table('payments')
                ->select('payments.provider')
                ->whereColumn('payments.order_id', 'orders.id')
                ->where('payments.status', PaymentStatus::Pending->value)
                ->whereIn('payments.provider', ProviderLabels::deferredProviders())
                ->limit(1)])
            ->get()
            ->groupBy(fn (Order $order): string => $order->getAttribute('pending_provider').'|'.$order->currency)
            ->map(function ($group): array {
                /** @var Order $first */
                $first = $group->first();
                $provider = (string) $first->getAttribute('pending_provider');

                return [
                    'provider' => $provider,
                    'providerLabel' => ProviderLabels::labelFor($provider),
                    'currency' => $first->currency,
                    'count' => $group->count(),
                    'gross' => (string) $group->reduce(
                        fn (string $sum, Order $order): string => bcadd($sum, (string) $order->total_gross, 2),
                        '0.00',
                    ),
                ];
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
            ->map(fn (object $row): array => [
                'currency' => $row->currency,
                'count' => (int) $row->orders_count,
                'gross' => (string) $row->gross,
            ])
            ->all();

        return response()->json([
            'paid' => array_values($paid),
            'open' => $open,
            'reversed' => $reversed,
            // The cash desk's own capability, `BookPayment` (ADR-0018).
            'canBook' => $dispatcher->can(CancelUncollectedOnSiteOrders::class, $event, $brandIds),
            // The pickup point's console (F5d, D-COM-31): offered to whoever may hand
            // goods over, and only once the event has a paid pickup order to hand over.
            'canHandOver' => $canHandOver,
            'pickupOrders' => $canHandOver ? $dispatcher->query(PickupOrdersQuery::class, $brandIds, $event)->count() : 0,
        ]);
    }
}
