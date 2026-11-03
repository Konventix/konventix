<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * D-CHK-06 (ADR-0094, #649): an abandoned checkout is kept for thirty days
 * and then deleted — it was never an order, and nothing about it is owed to
 * anybody. Scheduled daily as `commerce:purge-abandoned-checkouts`.
 *
 * What goes, per order, in one transaction: its order lines (their discount
 * rows go with them, `order_line_discounts` cascades), the coupon uses it had
 * reserved and gave back, its payment attempts, the cart that became it with
 * that cart's lines, and the order itself. Registration deletes its own
 * never-paid registrations on its own clock (`registration:purge-abandoned`,
 * slice AP2); nothing here reads or announces anything across the module
 * boundary (ADR-0004).
 *
 * **What is never deleted**, however old: an order holding money — a
 * succeeded or reversed payment, a payment with a receipt time, a reversal
 * row, so also unapplied money that arrived after the checkout ended
 * (ADR-0057 point 9) — an order holding an invoice or a credit note
 * (ADR-0031), and an order whose coupon use is not plainly given back. Every
 * condition is asked again under the order's lock, since a late payment can
 * land at any moment. Thirty days lie past the seven the hourly
 * reconciliation asks a provider about a pending attempt
 * (`ReconcilePayments::PENDING_MAX_AGE_DAYS`), so late money finds its order
 * before the order can go.
 *
 * Each deletion is audited (`commerce.order.abandoned-checkout-purged`), with
 * the order's reference, total and timestamps and no personal data.
 */
final class PurgeAbandonedCheckouts implements AuthorizesRows, AuthorizingAction
{
    public const string AUDIT_ACTION = 'commerce.order.abandoned-checkout-purged';

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageProducts;
    }

    /**
     * A sweep over every brand that deletes rows: only the scheduler runs it.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    /**
     * @return int the number of abandoned checkouts deleted
     */
    public function handle(): int
    {
        $purged = 0;

        $candidates = Order::withoutBrandScope()
            ->where('status', OrderStatus::Abandoned)
            ->where('abandoned_at', '<=', now()->subDays(AbandonedCheckouts::RETENTION_DAYS))
            ->whereNotExists(Order::invoiceExists())
            ->whereNotExists(AbandonedCheckouts::creditNoteExists())
            ->whereNotExists(self::moneyExists())
            ->whereNotExists(self::reversalExists())
            ->orderBy('id')
            ->pluck('id');

        foreach ($candidates as $orderId) {
            if ($this->purge((string) $orderId)) {
                $purged++;
            }
        }

        return $purged;
    }

    private function purge(string $orderId): bool
    {
        return DB::transaction(function () use ($orderId): bool {
            $order = Order::withoutBrandScope()->whereKey($orderId)->lockForUpdate()->first();

            if ($order === null || ! $this->stillPurgeable($order)) {
                return false;
            }

            if (CouponRedemption::withoutBrandScope()
                ->where('order_id', $order->id)
                ->where('state', '!=', CouponRedemptionState::Released)
                ->exists()) {
                Log::warning('An abandoned checkout still holds a coupon use that was not given back; it was not purged (D-CHK-06).', [
                    'order_id' => $order->id,
                    'brand_id' => $order->brand_id,
                ]);

                return false;
            }

            // Lines first: their discount rows cascade with them and are what
            // still references the coupon uses below.
            OrderLine::withoutBrandScope()->where('order_id', $order->id)->delete();
            CouponRedemption::withoutBrandScope()->where('order_id', $order->id)->delete();
            Payment::withoutBrandScope()->where('order_id', $order->id)->delete();
            // The cart's lines and coupon codes cascade with it.
            Cart::withoutBrandScope()->where('checked_out_order_id', $order->id)->delete();

            $order->delete();

            $this->auditRecorder->record(
                action: self::AUDIT_ACTION,
                subjectId: $order->id,
                brandId: $order->brand_id,
                context: [
                    'settles_type' => $order->settles_type,
                    'total_gross' => (string) $order->total_gross,
                    'currency' => $order->currency,
                    'placed_at' => $order->created_at?->toIso8601String(),
                    'abandoned_at' => $order->abandoned_at?->toIso8601String(),
                ],
            );

            return true;
        });
    }

    /**
     * The candidate query's conditions, asked again under the lock.
     */
    private function stillPurgeable(Order $order): bool
    {
        return $order->status === OrderStatus::Abandoned
            && $order->abandoned_at !== null
            && $order->abandoned_at->lessThanOrEqualTo(now()->subDays(AbandonedCheckouts::RETENTION_DAYS))
            && Order::withoutBrandScope()
                ->whereKey($order->id)
                ->whereNotExists(Order::invoiceExists())
                ->whereNotExists(AbandonedCheckouts::creditNoteExists())
                ->whereNotExists(self::moneyExists())
                ->whereNotExists(self::reversalExists())
                ->exists();
    }

    /**
     * Money on the order: a succeeded or reversed payment, or a payment with
     * a receipt time. A reversal row is asked apart (`reversalExists()`).
     *
     * @return Closure(QueryBuilder): QueryBuilder
     */
    private static function moneyExists(): Closure
    {
        return static fn (QueryBuilder $payments): QueryBuilder => $payments
            ->select(DB::raw('1'))
            ->from('payments')
            ->whereColumn('payments.order_id', 'orders.id')
            ->where(static fn (QueryBuilder $money): QueryBuilder => $money
                ->whereIn('payments.status', [PaymentStatus::Succeeded->value, PaymentStatus::Reversed->value])
                ->orWhereNotNull('payments.received_at'));
    }

    /**
     * @return Closure(QueryBuilder): QueryBuilder
     */
    private static function reversalExists(): Closure
    {
        return static fn (QueryBuilder $reversals): QueryBuilder => $reversals
            ->select(DB::raw('1'))
            ->from('payment_reversals')
            ->whereColumn('payment_reversals.order_id', 'orders.id');
    }
}
