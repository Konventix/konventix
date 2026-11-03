<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Commerce\Settlement\SettlementInstructions;

/**
 * ADR-0048 point 3: the operators' half of `PaymentFailed` —
 * `SendPaymentFailedMailOnPaymentFailed` tells the payer, this raises
 * `commerce.payment-failed` on Messaging's chains (D-NTF-09, #649 AP5), on the
 * same `commerce.operations` topic and template as every Commerce notice. Runs
 * regardless of whether the payer mail sent: an order with no payer still
 * needs the orga's attention. Who hears about it and when is the chain's
 * question — by default the operator's admins at once and the brand's shop
 * managers four hours later (D-NTF-06).
 *
 * Dedupe key `payment-failed:{orderId}`: one notice per order, so a second
 * failed attempt on the same order — a payer retrying a declined card — does
 * not page anybody again. An abandoned attempt never gets here (D-CHK-02).
 *
 * The admin order link is absolute through `Operations\AdminUrl` — see
 * `NotifyOperatorsOnStockExhausted`'s docblock for why that doorway and
 * not the `Operator` model directly.
 */
final class NotifyOperatorsOnPaymentFailed
{
    public function __construct(
        private readonly OperationsNotices $notices,
        private readonly AdminUrl $adminUrl,
    ) {}

    public function handle(PaymentFailed $event): void
    {
        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $orderNumberShort = SettlementInstructions::orderReference($order);
        $title = "Zahlung fehlgeschlagen: Bestellung {$orderNumberShort}";
        $detail = $title.'. '.$this->reasonSentence($event->reasonCode);
        $url = $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]);

        $this->notices->raiseNotice(OperationsNoticeKind::PaymentFailed, $event->brandId, $order->id, $order->id, $title, $detail, $url);
    }

    /**
     * Same mapping as `SendPaymentFailedMailOnPaymentFailed::reasonSentence()`
     * — real `reasonCode` values from the PSP webhook controllers, not the
     * illustrative wording sketched during planning.
     */
    private function reasonSentence(string $reasonCode): string
    {
        return match ($reasonCode) {
            'expired', 'checkout_expired' => 'Die Zahlung ist abgelaufen.',
            'canceled' => 'Die Zahlung wurde abgebrochen.',
            default => 'Die Zahlung konnte nicht abgeschlossen werden.',
        };
    }
}
