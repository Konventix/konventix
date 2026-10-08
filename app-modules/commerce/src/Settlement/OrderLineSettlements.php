<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;

/**
 * The one place `OrderLineSettled` is produced, shared by every path that
 * marks a cart order paid: `RecordPaymentSuccess` (a provider's payment) and
 * `ManualSettlementAdapter` (a console booking, which has no pending payment
 * to run through it). Without it a hand-booked cart order would be paid
 * while its registrations never confirm.
 */
final class OrderLineSettlements
{
    /**
     * `OrderLineSettled` per line, **cart orders only** (`OrderLineSettled`'s
     * own docblock explains why): a `settles_type: 'registration'` order —
     * still produced directly for `invoice` settlements and for `instant`
     * ones placed before ADR-0080 — has exactly one thing to confirm, and
     * `OrderPaid` already says which. Only a cart checkout's order settles
     * more than one thing at once, so only it needs a per-line event to say
     * which of them were paid.
     */
    public function emitFor(Order $order, Payment $payment): void
    {
        if ($order->settles_type !== 'cart') {
            return;
        }

        $lines = OrderLine::withoutBrandScope()->where('order_id', $order->id)->orderBy('position')->get();

        foreach ($lines as $line) {
            if ($line->settles_kind === null || $line->settles_ref === null) {
                continue;
            }

            event(new OrderLineSettled(
                orderId: $order->id,
                brandId: $order->brand_id,
                kind: $line->settles_kind,
                refId: $line->settles_ref,
                orderRequestKey: $order->request_key,
                amountGross: $line->line_gross,
                currency: $payment->currency,
                paidAt: $order->paid_at->toIso8601String(),
                settlementAccountId: $payment->settlement_account_id,
            ));
        }
    }
}
