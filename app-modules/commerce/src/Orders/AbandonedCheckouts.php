<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\RecordPaymentFailure;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * "A checkout that was abandoned is not an order" (D-CHK-01, ADR-0094,
 * issue #649) — the one place that says which orders end as
 * `OrderStatus::Abandoned` rather than `Cancelled`, so the checkout-grace
 * sweep (`Actions\ExpireCarts`) and the one-off reclassification of old
 * rows (`Actions\ReclassifyAbandonedOrders`, D-CHK-07) cannot disagree.
 *
 * An order is an abandoned checkout when nothing about it was ever more than
 * a payer looking at a payment page:
 *
 * - no invoice and no credit note — a document makes it a receivable
 *   (ADR-0031, #619);
 * - no payment a person booked or waits to book — a bank transfer, a door
 *   payment or a manual booking (ADR-0081), in any state;
 * - no money: no succeeded or reversed payment, unapplied or not;
 * - every hosted attempt ended for one of `RecordPaymentFailure::ABANDON_REASONS`
 *   (Stripe `checkout_expired`, Mollie `expired`/`canceled`, Unzer
 *   `canceled`, `superseded`), or is still `pending` (the provider told the
 *   sweep nothing was paid, #231), or there never was one.
 *
 * A real failure — Stripe `async_payment_failed`, Mollie `failed`, anything
 * else a provider reported — keeps the order `cancelled`, as before 0.37.0:
 * somebody tried to pay and could not, which an operator may want to see.
 *
 * Whatever is not explicitly an abandonment counts against it: a failed or
 * expired row with an unknown or empty reason disqualifies the order. The
 * safe direction is `cancelled`, which only means "shown and kept".
 */
final class AbandonedCheckouts
{
    /**
     * The reason `OrderCancelled` and `OrderLineCancelled` carry for an
     * abandoned checkout (D-CHK-01). Everything that hangs on an order
     * called off unpaid — a coupon use (`ReleaseCouponRedemptionsOnOrderCancelled`)
     * among them — treats it like `payment_window_expired`, which it replaces
     * for these orders.
     */
    public const string REASON = 'checkout_abandoned';

    /**
     * How long an abandoned checkout is kept before
     * `commerce:purge-abandoned-checkouts` deletes it (D-CHK-06). Above the
     * seven days the payment reconciliation still asks a provider about a
     * pending attempt (`ReconcilePayments::PENDING_MAX_AGE_DAYS`), so money
     * that turns up late finds its order.
     */
    public const int RETENTION_DAYS = 30;

    /**
     * Whether `$order` ends as an abandoned checkout, asked of an order the
     * caller is about to call off. The caller has already decided the order
     * may be called off (pending, on the clock, the provider asked); this
     * answers only *how*.
     */
    public static function qualifies(Order $order): bool
    {
        return Order::withoutBrandScope()
            ->whereKey($order->getKey())
            ->whereNotExists(Order::invoiceExists())
            ->whereNotExists(self::creditNoteExists())
            ->whereNotExists(self::disqualifyingPaymentExists())
            ->exists();
    }

    /**
     * A payment row that makes the order more than an abandoned checkout.
     * Names `orders.id`, so it works from any query whose outer table is
     * `orders` (the shape of `Order::personSettledPaymentExists()`).
     *
     * @return Closure(QueryBuilder): QueryBuilder
     */
    public static function disqualifyingPaymentExists(): Closure
    {
        return static fn (QueryBuilder $payments): QueryBuilder => $payments
            ->select(DB::raw('1'))
            ->from('payments')
            ->whereColumn('payments.order_id', 'orders.id')
            ->where(static fn (QueryBuilder $row): QueryBuilder => $row
                ->whereIn('payments.provider', SettlementAccount::PERSON_SETTLED_PROVIDERS)
                ->orWhereNotNull('payments.booked_by_user_id')
                ->orWhereNotNull('payments.received_at')
                ->orWhereNotIn('payments.status', [
                    PaymentStatus::Pending->value,
                    PaymentStatus::Superseded->value,
                    PaymentStatus::Failed->value,
                    PaymentStatus::Expired->value,
                ])
                ->orWhere(static fn (QueryBuilder $ended): QueryBuilder => $ended
                    ->whereIn('payments.status', [PaymentStatus::Failed->value, PaymentStatus::Expired->value])
                    ->where(static fn (QueryBuilder $reason): QueryBuilder => $reason
                        ->whereNull('payments.failure_reason')
                        ->orWhereNotIn('payments.failure_reason', RecordPaymentFailure::ABANDON_REASONS))));
    }

    /**
     * @return Closure(QueryBuilder): QueryBuilder
     */
    public static function creditNoteExists(): Closure
    {
        return static fn (QueryBuilder $creditNotes): QueryBuilder => $creditNotes
            ->select(DB::raw('1'))
            ->from('credit_notes')
            ->whereColumn('credit_notes.order_id', 'orders.id');
    }
}
