<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Coupons\LineDiscounts;
use Konventix\Commerce\Data\OrderConfirmationMailData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Fulfillment\DescribeFulfillment;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\PayerUrls;
use Konventix\Commerce\Settlement\PayLink;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\MessageAlreadyLogged;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use RuntimeException;
use Throwable;

/**
 * ADR-0048 point 3: the module that owns an event owns its mail — a cart
 * checkout's own order confirmation, sent the moment `PlaceOrderFromCart`
 * places the order (`OrderPlaced`, `settlesType: 'cart'`).
 *
 * A direct order (`settlesType: 'registration'`) gets no confirmation here:
 * Registration already tells the registrant their submission went through,
 * and — where invoice-settled — `PlaceOrderFromSettlementRequest` mails the
 * Rechnung itself moments later. A second "your order" mail on top of
 * either would be noise, not news.
 *
 * The payer is always an account holder for a cart order (ADR-0044, a cart
 * is person-owned from the moment it opens) — `payer_user_id` missing here
 * would be a data bug, not a legitimate "no address" case, so it is logged
 * and skipped rather than silently accepted. A `SendMessage` failure (no
 * resolvable address in the recipient read model) is caught the same way
 * `PromoteFromWaitlist::notify()` catches one — the order stands either
 * way.
 *
 * Queued after commit (0.24.2 A4b): the checkout request no longer waits for
 * the order-confirmation log row; the order, the stock and the checked-out
 * cart are committed when the worker reads them.
 *
 * **No mail before a hosted payment (D-CHK-04, #649).** A cart sent to
 * Stripe, Mollie or Unzer gets no confirmation at placement: the payer is on
 * the provider's page that same second, and a mail saying "your reservation
 * holds until …, pay now" for an order that is either paid a minute later
 * (`commerce.invoice-paid` follows) or abandoned is noise either way —
 * production sent one per click. What follows the payment stays exactly as
 * it was. A €0 cart (`none`), the local development checkout (`null`) and
 * every route a person settles keep their mails.
 */
final class SendOrderConfirmationOnOrderPlaced implements ShouldQueue
{
    use InteractsWithQueue;

    /**
     * The hosted PSPs whose checkout sends no confirmation at placement
     * (D-CHK-04).
     *
     * @var list<string>
     */
    public const array HOSTED_PSP_PROVIDERS = [
        SettlementAccount::PROVIDER_STRIPE,
        SettlementAccount::PROVIDER_MOLLIE,
        SettlementAccount::PROVIDER_UNZER,
    ];

    public bool $afterCommit = true;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly PayerUrls $payerUrls,
        // One instance per class, not one per formatted value: the service
        // memoises the operator's chosen formats (review finding 6).
        private readonly OperatorDateTimeFormat $dates,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly LineDiscounts $lineDiscounts,
    ) {}

    public function handle(OrderPlaced $event): void
    {
        if ($event->settlesType !== 'cart') {
            return;
        }

        // ADR-0071: a cart placed for bank transfer or the entrance hears
        // from `ConfirmDeferredSettlementOnOrderSettlementDeferred` instead —
        // with the bank details or the desk reference — not first "your
        // reservation holds until …, pay now". A cart paid by invoice (#619)
        // gets its Rechnung mailed, as an invoice type's order does
        // (`SendInvoiceMail`): that is its confirmation.
        if (in_array($event->settlementProvider, [...SettlementAccount::DEFERRED_PROVIDERS, InvoiceRoute::KEY], true)) {
            return;
        }

        // D-CHK-04: a hosted PSP checkout hears nothing before the payment.
        if (in_array($event->settlementProvider, self::HOSTED_PSP_PROVIDERS, true)) {
            return;
        }

        $order = Order::withoutBrandScope()->whereKey($event->orderId)->with('lines')->first();

        if ($order === null) {
            return;
        }

        if ($order->payer_user_id === null) {
            Log::warning('Cart order placed with no payer; skipping order confirmation mail.', [
                'order_id' => $order->id,
                'brand_id' => $event->brandId,
            ]);

            return;
        }

        try {
            $this->send($event, $order);
        } catch (RuntimeException $exception) {
            Log::warning('Order confirmation mail could not be sent.', [
                'order_id' => $order->id,
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    public function failed(OrderPlaced $event, Throwable $exception): void
    {
        Log::error('commerce.order-confirmation mail lost after its retries.', [
            'order_id' => $event->orderId,
            'brand_id' => $event->brandId,
            'reason' => $exception->getMessage(),
        ]);
    }

    private function send(OrderPlaced $event, Order $order): void
    {
        // A retry after a throw past SendMessage's log row must not send twice.
        $correlationKey = "order:{$event->orderId}:confirmation";

        if (app(MessageAlreadyLogged::class)->handle($event->brandId, $correlationKey, 'commerce.order-confirmation')) {
            return;
        }

        // #131, whole-branch review finding 2: one answer for "how long is
        // this payable", shared with the pay pages, the payment-failed mail
        // and the sweep that acts on it — a cart order's checked-out cart
        // expiry here, a direct registration order's sixty minutes there.
        $payableUntil = app(PaymentWindow::class)->endsFor($order);
        $zone = $this->brandTimezone->handle($event->brandId);

        // Spec §8: a €0 order settles in the same request that placed it —
        // there is nothing to pay, no window and no pay link to offer.
        $settlesWithoutPayment = $event->settlementProvider === SettlementAccount::PROVIDER_NONE;

        // Spec §11: each line at its list price, then one row per code.
        $discounts = $this->lineDiscounts->forOrder($order);

        // F5b (ADR-0087): where the goods are collected, as it is now.
        $fulfillment = app(DescribeFulfillment::class)->mailFieldsFor($order);

        $this->sendMessage->handle(new SendMessageRequest(
            recipientId: $order->payer_user_id,
            templateKey: 'commerce.order-confirmation',
            payload: new OrderConfirmationMailData(
                orderNumberShort: SettlementInstructions::orderReference($order),
                recipientName: $order->billing_party?->displayName(),
                // On the brand's clock, not the deployment's (#131/#5): a mail
                // that names an hour the payer never saw is a mail about a
                // different order.
                placedAt: $this->dates->dateTime(Carbon::parse($event->placedAt), $zone),
                lines: array_values($order->lines
                    ->map(fn (OrderLine $line): array => [
                        'label' => $line->label,
                        'quantity' => $line->quantity,
                        'lineGross' => bcadd((string) $line->line_gross, $discounts->grossForLine((string) $line->getKey()), 2),
                    ])
                    ->all()),
                totalGross: $order->total_gross,
                currency: $order->currency,
                paid: $settlesWithoutPayment || $order->status === OrderStatus::Paid,
                reservationUntil: $settlesWithoutPayment || $payableUntil === null ? null : $this->dates->dateTime($payableUntil, $zone),
                ordersUrl: $this->payerUrls->orders($event->brandId),
                // The order's own page (Task 9 of the 2026-09-21 bugfix
                // round): the mail is about this order, so it lands on it.
                orderUrl: $this->payerUrls->order($order),
                // GitLab #5: an unpaid order's confirmation says where to pay
                // it. `PayLink` owns the rule so this mail and the
                // payment-failed one cannot point at different places.
                payUrl: $settlesWithoutPayment ? null : $this->payUrl($event->brandId, $order),
                subtotalGross: $discounts->isEmpty() ? null : bcadd((string) $order->total_gross, $discounts->totalGross(), 2),
                coupons: array_map(
                    static fn (array $row): array => ['code' => $row['code'], 'discountGross' => $row['discountGross']],
                    $discounts->perCode(),
                ),
                fulfillmentType: $fulfillment['fulfillmentType'],
                pickupPointName: $fulfillment['pickupPointName'],
                pickupAddress: $fulfillment['pickupAddress'],
                pickupCode: $fulfillment['pickupCode'],
                minimumAge: $fulfillment['minimumAge'],
            ),
            brandId: $event->brandId,
            correlationKey: $correlationKey,
        ));
    }

    private function payUrl(string $brandId, Order $order): ?string
    {
        $link = app(PayLink::class)->forOrder($order);

        return $link === null ? null : $this->payerUrls->route($brandId, $link['route'], $link['parameters']);
    }
}
