<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Throwable;

/**
 * ADR-0057 point 9 / #6: money arrived for an order the checkout-grace
 * sweep had already cancelled. The payment is recorded `succeeded` — it
 * really moved — and nothing else happens automatically: the operator may
 * prefer to reinstate the registration while the quota allows, or to refund
 * through the payment's own account. This notice is what puts that decision
 * in front of a human, on the same `commerce.operations` topic every other
 * shop-operator notice uses — since 0.37.0 as `commerce.payment-unapplied` on
 * Messaging's chains (D-NTF-09, #649 AP5), about the payment.
 *
 * Dedupe key `payment-unapplied:{paymentId}`: the money arrived once, so a
 * redelivered event or a reconciliation that finds it again is no new notice.
 *
 * **Queued after commit** (#718): `PaymentUnapplied` is fired inside
 * `RecordPaymentSuccess`'s transaction, and a bug in raising a notice must
 * not roll back the record of money that really moved. The dedupe key is
 * what makes the retry safe; a notice lost after its retries is logged at
 * error level, and the payment itself stays visible beside the reversals.
 *
 * No payer mail: telling the payer "your money arrived and we did nothing
 * with it" before an operator has decided would be worse than saying
 * nothing.
 */
final class NotifyOperatorsOnPaymentUnapplied implements ShouldQueue
{
    use InteractsWithQueue;

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        private readonly OperationsNotices $notices,
        private readonly AdminUrl $adminUrl,
    ) {}

    public function handle(PaymentUnapplied $event): void
    {
        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $orderNumberShort = SettlementInstructions::orderReference($order);
        $title = "Zahlung ohne offene Bestellung: {$orderNumberShort}";
        $detail = sprintf(
            '%s. %s %s sind über %s eingegangen, die Bestellung steht auf "%s". Ob erstattet oder die Anmeldung wiederhergestellt wird, entscheidet der Veranstalter.',
            $title,
            $event->amount,
            $event->currency,
            $event->provider,
            $order->status->value,
        );

        $url = $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]);

        $this->notices->raiseNotice(OperationsNoticeKind::PaymentUnapplied, $event->brandId, $event->paymentId, $event->paymentId, $title, $detail, $url);
    }

    public function failed(PaymentUnapplied $event, Throwable $exception): void
    {
        Log::error('commerce.payment-unapplied notice lost after its retries.', [
            'payment_id' => $event->paymentId,
            'order_id' => $event->orderId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }
}
