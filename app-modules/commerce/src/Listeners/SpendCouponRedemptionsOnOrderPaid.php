<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\SpendCouponRedemptions;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Spec §7: `OrderPaid` spends the order's reserved uses — whichever path
 * paid it (provider webhook, booking, a €0 order settling itself).
 */
final class SpendCouponRedemptionsOnOrderPaid
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(OrderPaid $event): void
    {
        $holdsUses = CouponRedemption::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('order_id', $event->orderId)
            ->exists();

        if (! $holdsUses) {
            return;
        }

        $order = Order::withoutBrandScope()->whereKey($event->orderId)->first();

        if ($order === null) {
            return;
        }

        $this->dispatcher->as(Actor::system('commerce:coupons'))->dispatch(SpendCouponRedemptions::class, $order);
    }
}
