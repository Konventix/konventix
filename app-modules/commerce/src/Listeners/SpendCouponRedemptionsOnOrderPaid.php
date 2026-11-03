<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\SpendCouponRedemptions;
use Konventix\Commerce\Events\OrderPaid;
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
        // One query: the order, but only if it holds redemptions. Most paid
        // orders hold none, and those must stay cheap.
        $order = Order::withoutBrandScope()
            ->whereKey($event->orderId)
            ->whereExists(static fn ($query) => $query
                ->selectRaw('1')
                ->from('coupon_redemptions')
                ->whereColumn('coupon_redemptions.order_id', 'orders.id')
                ->where('coupon_redemptions.brand_id', $event->brandId))
            ->first();

        if ($order === null) {
            return;
        }

        $this->dispatcher->as(Actor::system('commerce:coupons'))->dispatch(SpendCouponRedemptions::class, $order);
    }
}
