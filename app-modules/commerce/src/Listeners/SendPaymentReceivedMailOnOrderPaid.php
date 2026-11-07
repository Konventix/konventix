<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Data\PaymentReceivedMailData;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Fulfillment\DescribeFulfillment;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\PayerUrls;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\MessageAlreadyLogged;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use RuntimeException;
use Throwable;

/**
 * Spec §5.1, controller ruling A1: when this `OrderPaid` settled an invoice
 * the payer already holds — issued open at placement for a bank transfer
 * (ADR-0071 point 5) — the payer is told the money arrived, how it was
 * paid, and that that Rechnung is now paid. For every settlement method:
 * the booked transfer, and a card or door payment after the payer switched
 * away from the transfer. `commerce.invoice-paid` is never sent for such an
 * invoice: `MarkInvoicePaid` does not re-render it (ADR-0031), so its
 * archived PDF still reads "payable by".
 *
 * `MarkInvoicePaid` emits no event, so "marked paid by this payment" is
 * read off the invoice row. **Queued after commit** (#718): `OrderPaid` is
 * fired inside the payment's transaction, and a mail must neither be able
 * to undo the payment nor be sent for one that rolled back. It also removes
 * the old dependency on registration order: the worker runs after
 * `IssueInvoiceOnOrderPaid`'s write is committed, so the row always
 * carries this payment's snapshot, wherever this listener is registered.
 * It counts only when all three hold:
 *
 * - the invoice is paid, by this event's settlement method;
 * - its `paid_at` is this event's `paidAt` — `IssueInvoiceOnOrderPaid`
 *   writes exactly that value, while an invoice paid earlier (a repayment
 *   of a reversed order, a replayed event) keeps its older `paid_at`
 *   (`MarkInvoicePaid` is idempotent);
 * - it was created before that moment. An invoice issued paid by this very
 *   payment (no open invoice existed: a plain card or door order) is
 *   created at or after the order's `paid_at` inside the same transaction;
 *   it keeps today's `commerce.invoice-paid` mail instead.
 *
 * A booked bank transfer that marked no open invoice paid (a repayment
 * after a reversal, a Rechnung withheld for a missing address) is still
 * confirmed, naming the order reference and no invoice number — unless
 * this payment issued a new invoice paid, which keeps today's
 * `commerce.invoice-paid` (review round 1, I1).
 *
 * A free order (amount 0, provider `none`) gets no such mail: nothing arrived.
 *
 * No payer (`payer_user_id` null) is logged and skipped; a `SendMessage`
 * refusal (a `RuntimeException`: suppressed or unreachable recipient) is
 * caught, as `SendPaymentFailedMailOnPaymentFailed` does. Anything else
 * retries, and a mail lost after its retries is logged at error level like
 * the other `OrderPaid` mails; a retry cannot send twice, because the
 * delivery log is asked first (keyed by the order and this payment's moment).
 */
final class SendPaymentReceivedMailOnOrderPaid implements ShouldQueue
{
    use InteractsWithQueue;

    public const string TEMPLATE_KEY = 'commerce.payment-received';

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly PayerUrls $urls,
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly LocaleResolver $localeResolver,
        private readonly Locales $locales,
    ) {}

    public function handle(OrderPaid $event): void
    {
        // Nothing arrived: a free order settles through `none` and its invoice
        // is created and marked paid in one transaction, which would otherwise
        // read as "marked paid by this payment" whenever the two whole-second
        // timestamps straddle a boundary.
        if ($event->settlementMethod === SettlementAccount::PROVIDER_NONE || ! is_numeric($event->amountPaid) || bccomp($event->amountPaid, '0', 2) <= 0) {
            return;
        }

        $paidAt = CarbonImmutable::parse($event->paidAt);
        $invoice = $this->invoiceMarkedPaidBy($event, $paidAt);

        if ($invoice === null && ! $this->isTransferWithoutNewInvoice($event, $paidAt)) {
            return;
        }

        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        if ($order->payer_user_id === null) {
            Log::info('Open invoice paid on an order with no payer account; no payment-received mail.', [
                'order_id' => $order->id,
                'brand_id' => $event->brandId,
            ]);

            return;
        }

        // A retry after a throw past SendMessage's log row must not send twice;
        // the payment's own moment keeps a repayment after a reversal apart.
        // Short on purpose: the column holds 64 characters.
        $correlationKey = "order:{$order->id}:paid:{$paidAt->getTimestamp()}";

        if (app(MessageAlreadyLogged::class)->handle($order->brand_id, $correlationKey, self::TEMPLATE_KEY)) {
            return;
        }

        $locale = $this->localeResolver->forUserId($order->payer_user_id, $order->brand_id);

        // F5b/F5c (ADR-0087): where the goods are collected, and the pickup
        // code this very payment made.
        $fulfillment = app(DescribeFulfillment::class)->mailFieldsFor($order);

        try {
            $this->sendMessage->handle(new SendMessageRequest(
                recipientId: $order->payer_user_id,
                templateKey: self::TEMPLATE_KEY,
                payload: new PaymentReceivedMailData(
                    orderNumberShort: SettlementInstructions::orderReference($order),
                    recipientName: $order->billing_party?->displayName(),
                    amount: $event->amountPaid,
                    currency: $event->currency,
                    receivedOn: $this->dates->date($paidAt, $this->brandTimezone->handle($order->brand_id)),
                    paidVia: $this->locales->within($locale, fn (): string => ProviderLabels::labelFor($event->settlementMethod)),
                    invoiceNumber: $invoice?->invoice_number,
                    orderUrl: $this->urls->order($order),
                    ordersUrl: $this->urls->orders($order->brand_id),
                    fulfillmentType: $fulfillment['fulfillmentType'],
                    pickupPointName: $fulfillment['pickupPointName'],
                    pickupAddress: $fulfillment['pickupAddress'],
                    pickupCode: $fulfillment['pickupCode'],
                    minimumAge: $fulfillment['minimumAge'],
                ),
                recipientLocale: $locale,
                brandId: $order->brand_id,
                correlationKey: $correlationKey,
            ));
        } catch (RuntimeException $exception) {
            Log::warning('Payment-received mail could not be sent.', [
                'order_id' => $order->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    public function failed(OrderPaid $event, Throwable $exception): void
    {
        Log::error('commerce.payment-received mail lost after its retries.', [
            'order_id' => $event->orderId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }

    private function invoiceMarkedPaidBy(OrderPaid $event, CarbonImmutable $paidAt): ?Invoice
    {
        $invoice = Invoice::withoutBrandScope()
            ->where('order_id', $event->orderId)
            ->where('brand_id', $event->brandId)
            ->where('paid_provider', $event->settlementMethod)
            ->where('paid_at', $paidAt)
            ->where('created_at', '<', $paidAt)
            ->first();

        return $invoice?->isPaid() === true ? $invoice : null;
    }

    /**
     * Review round 1 (I1): a booked transfer that marked no open invoice
     * paid — a repayment of a reversed order whose invoice was paid before,
     * or an order whose Rechnung is withheld for a missing address (#4) —
     * is still confirmed, by order reference alone. Not when this payment
     * issued a new invoice paid: that one gets today's
     * `commerce.invoice-paid`, and a second mail would say the same thing.
     */
    private function isTransferWithoutNewInvoice(OrderPaid $event, CarbonImmutable $paidAt): bool
    {
        if ($event->settlementMethod !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return false;
        }

        return ! Invoice::withoutBrandScope()
            ->where('order_id', $event->orderId)
            ->where('brand_id', $event->brandId)
            ->where('created_at', '>=', $paidAt)
            ->exists();
    }
}
