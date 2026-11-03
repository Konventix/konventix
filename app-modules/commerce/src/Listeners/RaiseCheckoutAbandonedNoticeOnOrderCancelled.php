<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Data\AbandonedCheckoutNoticeData;
use Konventix\Commerce\Documents\DocumentNumberFormat;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;

/**
 * D-NTF-08 (#649 AP5): an order that ended as an abandoned checkout is one
 * entry of `commerce.checkout-abandoned`, whose default delivery is the 08:00
 * summary (`Notices\AbandonedCheckoutSummary`) — never a page of its own,
 * however many sessions the buyer opened (D-CHK-02).
 *
 * Fed by the order's end, not by each attempt: `OrderCancelled` with
 * `AbandonedCheckouts::REASON` fires exactly once per order, after the
 * checkout-grace sweep committed it (`ExpireCarts`), when every attempt is
 * over — so the attempt count it records is final, and the dedupe key
 * `checkout-abandoned:{orderId}` keeps a replayed event one entry. Every
 * other cancellation reason is somebody else's news.
 *
 * The title and detail are composed in the brand's language: they are what an
 * operator who switched the type to a chain would be paged with.
 */
final class RaiseCheckoutAbandonedNoticeOnOrderCancelled
{
    public function __construct(
        private readonly OperationsNotices $notices,
        private readonly AdminUrl $adminUrl,
        private readonly LocaleResolver $localeResolver,
        private readonly Locales $locales,
    ) {}

    public function handle(OrderCancelled $event): void
    {
        if ($event->reasonCode !== AbandonedCheckouts::REASON) {
            return;
        }

        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $attempts = Payment::withoutBrandScope()->where('order_id', $order->id)->count();
        $reference = SettlementInstructions::orderReference($order);
        $locale = $this->localeResolver->forUserId(null, $event->brandId);

        [$title, $detail] = $this->locales->within($locale, function () use ($order, $reference, $attempts): array {
            $title = __('Checkout abandoned: order :reference', ['reference' => $reference]);

            return [$title, trans_choice(':title. :amount, :count payment attempt.|:title. :amount, :count payment attempts.', $attempts, [
                'title' => $title,
                'amount' => DocumentNumberFormat::money((string) $order->total_gross, $order->currency),
            ])];
        });

        $this->notices->raise(
            OperationsNoticeKind::CheckoutAbandoned,
            $event->brandId,
            $order->id,
            $order->id,
            new AbandonedCheckoutNoticeData(
                kind: OperationsNoticeKind::CheckoutAbandoned,
                title: $title,
                detail: $detail,
                url: $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]),
                orderId: $order->id,
                payerUserId: $order->payer_user_id,
                amount: (string) $order->total_gross,
                currency: $order->currency,
                attempts: $attempts,
                startedAt: ($order->created_at ?? now())->toIso8601String(),
            ),
        );
    }
}
