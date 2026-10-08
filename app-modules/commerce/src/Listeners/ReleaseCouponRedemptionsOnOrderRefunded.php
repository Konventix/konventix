<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\RecordRefund;
use Konventix\Commerce\Actions\ReleaseCouponRedemptions;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * D-CPN-10, ADR-0081: a whole refund gives the use back; a partial refund
 * or a quantity reduction never does — the rest of the order still stands on
 * the discounted price.
 */
final class ReleaseCouponRedemptionsOnOrderRefunded
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(OrderRefunded $event): void
    {
        if (! $event->whole) {
            return;
        }

        $this->dispatcher->as(Actor::system('commerce:coupons'))
            ->dispatch(ReleaseCouponRedemptions::class, $event->orderId, RecordRefund::REASON_ORDER_REFUNDED);
    }
}
