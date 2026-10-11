<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Orders\BulkCancelOutcome;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Throwable;

/**
 * The shared loop of the bulk "cancel unpaid orders" Actions (#359): each
 * order goes through `CancelUnpaidOrder` on its own, in its own transaction,
 * so one refusal or failure never stops the batch. The order is re-read and
 * re-checked by `CancelUnpaidOrder` itself, so an order paid between the
 * preview and the run is skipped, not cancelled.
 */
trait CancelsUnpaidOrdersInBulk
{
    /**
     * `$previewedIds` is what the operator confirmed on the list: the run is
     * the intersection of that list with the live selection, so an order that
     * became eligible after the preview is never cancelled, and one that
     * stopped being eligible is reported as skipped. `null` means no preview
     * (a caller with no confirmation step): the whole live selection.
     *
     * `$stillEligible` is asked per order on the locked row inside
     * `CancelUnpaidOrder`'s transaction (an extend or a payment between
     * selection and cancel).
     *
     * @param  Builder<Order>  $orders  the live selection
     * @param  Builder<Order>  $scope  every order the run may touch, eligible or not
     * @param  list<string>|null  $previewedIds
     * @param  \Closure(Order): bool  $stillEligible
     */
    private function cancelEach(Builder $orders, Builder $scope, CancelUnpaidOrder $cancelUnpaidOrder, ?array $previewedIds, \Closure $stillEligible): BulkCancelOutcome
    {
        $actor = app(ActorContext::class)->current();
        $userId = match (true) {
            $actor === null, $actor->type === ActorType::System => null,
            $actor->type === ActorType::User => $actor->id,
            default => $actor->onBehalfOfUserId(),
        };

        $items = [];

        $live = $orders->orderBy('id')->get()->keyBy(fn (Order $order): string => (string) $order->getKey());

        if ($previewedIds !== null) {
            $previewedIds = array_values(array_unique($previewedIds));
            sort($previewedIds);

            // Previewed but no longer eligible: reported, never cancelled.
            // Ids outside the person's scope are not reported at all.
            foreach ($scope->whereIn('id', array_values(array_diff($previewedIds, $live->keys()->all())))->orderBy('id')->get() as $gone) {
                $items[] = [
                    'orderId' => (string) $gone->getKey(),
                    'reference' => SettlementInstructions::orderReference($gone),
                    'cancelled' => false,
                    'reason' => __('The order is no longer overdue or no longer waiting for payment.'),
                ];
            }

            $live = $live->only($previewedIds);
        }

        foreach ($live as $order) {
            $item = [
                'orderId' => (string) $order->getKey(),
                'reference' => SettlementInstructions::orderReference($order),
                'cancelled' => false,
                'reason' => null,
            ];

            try {
                $cancelUnpaidOrder->handle($order, $userId, $stillEligible);
                $item['cancelled'] = true;
            } catch (Throwable $exception) {
                if (! $exception instanceof \RuntimeException) {
                    Log::warning('Bulk cancel of an unpaid order failed.', [
                        'order_id' => $order->getKey(),
                        'exception' => $exception::class,
                        'reason' => $exception->getMessage(),
                    ]);
                }

                $item['reason'] = $exception instanceof \RuntimeException
                    ? $exception->getMessage()
                    : __('The order could not be cancelled.');
            }

            $items[] = $item;
        }

        return new BulkCancelOutcome($items);
    }
}
