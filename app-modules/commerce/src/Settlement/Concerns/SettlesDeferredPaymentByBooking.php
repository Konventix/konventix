<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement\Concerns;

use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Models\Order;

/**
 * The two `SettlementAdapter` methods both deferred adapters share
 * (ADR-0071 point 2, spec §4.3): marking paid is the settle path every
 * webhook uses, applied to the order's pending row of this provider, and a
 * refund is the organizer's own transfer back — nothing to instruct, no
 * provider reference (#247), exactly as for `manual`.
 */
trait SettlesDeferredPaymentByBooking
{
    abstract protected function deferredProvider(): string;

    public function markOrderPaid(
        string $accountId,
        Order $order,
        string $amountPaid,
        string $currency,
        string $settlementMethod,
    ): Order {
        $payment = $order->pendingDeferredPayment();

        if ($payment === null || $payment->provider !== $this->deferredProvider()) {
            return $order;
        }

        app(RecordPaymentSuccess::class)->handle($payment);

        return $order->refresh();
    }

    public function refund(
        string $accountId,
        Order $order,
        string $amount,
        string $currency,
    ): ?string {
        return null;
    }
}
