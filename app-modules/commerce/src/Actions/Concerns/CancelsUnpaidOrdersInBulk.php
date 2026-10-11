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
     * @param  Builder<Order>  $orders
     */
    private function cancelEach(Builder $orders, CancelUnpaidOrder $cancelUnpaidOrder): BulkCancelOutcome
    {
        $actor = app(ActorContext::class)->current();
        $userId = match (true) {
            $actor === null, $actor->type === ActorType::System => null,
            $actor->type === ActorType::User => $actor->id,
            default => $actor->onBehalfOfUserId(),
        };

        $items = [];

        foreach ($orders->orderBy('id')->get() as $order) {
            $item = [
                'orderId' => (string) $order->getKey(),
                'reference' => SettlementInstructions::orderReference($order),
                'cancelled' => false,
                'reason' => null,
            ];

            try {
                $cancelUnpaidOrder->handle($order, $userId);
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
