<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Commerce\Documents\DocumentNumberFormat;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Notices\OperationsNotices;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Operators\OperatorDateTimeFormat;

/**
 * #359: a new order that waits for a bank transfer is news for the people
 * who will have to book the money. Same template and topic as every other
 * shop-operator notice (`commerce.operations`), raised since 0.37.0 as
 * `commerce.deferred-order-placed` on Messaging's chains (D-NTF-09, #649
 * AP5); one message is both the in-app note and the mail. Entrance (on-site)
 * orders are not announced.
 *
 * The event fires once per start, but a replayed event must still not
 * notify twice: the dedupe key `deferred-order-placed:{orderId}` is that
 * guard now, in Messaging's table rather than an atomic cache key.
 *
 * One payload for every recipient of the chain, so the title is written in
 * the brand's language (before 0.37.0 each recipient's own; the template's
 * frame still follows the recipient).
 */
final class NotifyOperatorsOnOrderSettlementDeferred
{
    public function __construct(
        private readonly OperationsNotices $notices,
        private readonly AdminUrl $adminUrl,
        private readonly ResolveBrandTimezone $brandTimezone,
        private readonly OperatorDateTimeFormat $dates,
        private readonly LocaleResolver $localeResolver,
        private readonly Locales $locales,
    ) {}

    public function handle(OrderSettlementDeferred $event): void
    {
        if ($event->provider !== SettlementAccount::PROVIDER_BANK_TRANSFER) {
            return;
        }

        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $reference = SettlementInstructions::orderReference($order);
        $zone = $this->brandTimezone->handle($event->brandId);
        $dueOn = $event->dueOn === null ? null : $this->dates->date(CarbonImmutable::parse($event->dueOn, $zone), $zone);
        $url = $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]);

        $locale = $this->localeResolver->forUserId(null, $event->brandId);

        [$title, $detail] = $this->locales->within($locale, function () use ($order, $reference, $dueOn): array {
            $amount = DocumentNumberFormat::money((string) $order->total_gross, $order->currency);
            $title = $dueOn === null
                ? __('New prepayment order :reference, :amount', ['reference' => $reference, 'amount' => $amount])
                : __('New prepayment order :reference, :amount, due :date', ['reference' => $reference, 'amount' => $amount, 'date' => $dueOn]);

            return [
                $title,
                __(':title. The order waits for a bank transfer; book the payment once the money has arrived.', ['title' => $title]),
            ];
        });

        $this->notices->raiseNotice(OperationsNoticeKind::DeferredOrderPlaced, $event->brandId, $order->id, $order->id, $title, $detail, $url);
    }
}
