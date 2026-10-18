<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Data\OperationsNoticeData;
use Konventix\Commerce\Documents\DocumentNumberFormat;
use Konventix\Commerce\Enums\OperationsNoticeKind;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Operations\AdminUrl;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\ResolveBrandTimezone;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Locales\LocaleResolver;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Operators\OperatorDateTimeFormat;
use Konventix\Platform\Permissions\PermissionHolders;
use RuntimeException;

/**
 * #359: a new order that waits for a bank transfer is news for the people
 * who will have to book the money. Same recipients, template and topic as
 * every other shop-operator notice (`commerce.operations`); one message is
 * both the in-app note and the mail. Entrance (on-site) orders are not
 * announced.
 *
 * The event fires once per start, but a replayed event must still not
 * notify twice, so an order-scoped atomic key guards the send.
 */
final class NotifyOperatorsOnOrderSettlementDeferred
{
    public function __construct(
        private readonly SendMessage $sendMessage,
        private readonly PermissionHolders $permissionHolders,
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

        // On the non-evicting store (0.24.0 spec §3): an LRU pass on the cache
        // instance would forget the marker and a redelivered event would
        // notify every operator a second time.
        if (! Cache::store((string) config('cache.persistent_store'))->add('commerce:deferred-order-notice:'.$order->id, true, now()->addDays(30))) {
            return;
        }

        $reference = SettlementInstructions::orderReference($order);
        $zone = $this->brandTimezone->handle($event->brandId);
        $dueOn = $event->dueOn === null ? null : $this->dates->date(CarbonImmutable::parse($event->dueOn, $zone), $zone);
        $url = $this->adminUrl->to($event->brandId, 'admin.orders.show', ['order' => $order->id]);

        $holders = $this->permissionHolders->userIdsWithPermission($event->brandId, Permission::ManageProducts->value);

        foreach ($holders as $userId) {
            try {
                $locale = $this->localeResolver->forUserId($userId, $event->brandId);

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

                $this->sendMessage->handle(new SendMessageRequest(
                    recipientId: $userId,
                    templateKey: 'commerce.operations-notice',
                    payload: new OperationsNoticeData(
                        kind: OperationsNoticeKind::DeferredOrderPlaced,
                        title: $title,
                        detail: $detail,
                        url: $url,
                    ),
                    brandId: $event->brandId,
                    topicKey: 'commerce.operations',
                    // Like every other shop-operator notice: a new order is
                    // worth the operator's attention now, not in a digest.
                    urgent: true,
                    correlationKey: 'deferred-order:'.$order->id,
                    recipientLocale: $locale,
                ));
            } catch (RuntimeException $exception) {
                Log::warning('Prepayment order operations notice could not be sent.', [
                    'user_id' => $userId,
                    'order_id' => $order->id,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }
    }
}
