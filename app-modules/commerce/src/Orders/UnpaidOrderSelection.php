<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\PaymentWindow;

/**
 * The two sets of unpaid orders an operator may cancel in one go (#359). One
 * definition, read by the preview Queries and by the bulk Actions, so the
 * list the operator confirms is exactly what the run works through.
 */
final class UnpaidOrderSelection
{
    public function __construct(private readonly PaymentWindow $window) {}

    /**
     * Pending orders with an open bank-transfer payment whose due day has
     * fully passed in their own brand's calendar (the due day itself is not
     * overdue — `PaymentWindow::dueDayHasPassed()`).
     *
     * @param  Builder<Order>  $orders
     * @param  list<string>  $brandIds
     * @return Builder<Order>
     */
    public function overdueBankTransfer(Builder $orders, array $brandIds): Builder
    {
        $orders->where('status', OrderStatus::Pending)
            ->whereExists($this->pendingPaymentOn(SettlementAccount::PROVIDER_BANK_TRANSFER))
            ->whereNotNull('settlement_due_on');

        if ($brandIds === []) {
            return $orders->whereRaw('1 = 0');
        }

        return $orders->where(function (Builder $perBrand) use ($brandIds): void {
            foreach ($brandIds as $brandId) {
                $perBrand->orWhere(fn (Builder $one) => $one
                    ->where('brand_id', $brandId)
                    ->where('settlement_due_on', '<', $this->window->brandToday($brandId)));
            }
        });
    }

    /**
     * Pending orders of one event with an open on-site payment (money that
     * was to be taken at the door and never was).
     *
     * @param  Builder<Order>  $orders
     * @return Builder<Order>
     */
    public function uncollectedOnSite(Builder $orders, string $eventId): Builder
    {
        return $orders
            ->where('status', OrderStatus::Pending)
            ->where('event_id', $eventId)
            ->whereExists($this->pendingPaymentOn(SettlementAccount::PROVIDER_ON_SITE));
    }

    /**
     * @return \Closure(QueryBuilder): QueryBuilder
     */
    private function pendingPaymentOn(string $provider): \Closure
    {
        return static fn (QueryBuilder $payments): QueryBuilder => $payments
            ->selectRaw('1')
            ->from('payments')
            ->whereColumn('payments.order_id', 'orders.id')
            ->where('payments.status', PaymentStatus::Pending->value)
            ->where('payments.provider', $provider);
    }
}
