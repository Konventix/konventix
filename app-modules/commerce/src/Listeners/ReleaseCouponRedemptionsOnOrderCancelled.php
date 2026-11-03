<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\CancelUnpaidOrder;
use Konventix\Commerce\Actions\ExpireRegistrationOrders;
use Konventix\Commerce\Actions\ReleaseCouponRedemptions;
use Konventix\Commerce\Actions\WithdrawRegistrationPayable;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Spec §7, ruling R9: an order cancelled because it never got paid — the
 * payment window lapsed, the checkout was abandoned (D-CHK-01), the registration ended first, an operator gave up a transfer nobody made — or cancelled after a
 * reversal left it unpaid gives its uses back. Any other reason is an
 * operator calling off an order whose money they keep: the use stays spent.
 */
final class ReleaseCouponRedemptionsOnOrderCancelled
{
    /** @var list<string> */
    public const array RELEASING_REASONS = [
        ExpireRegistrationOrders::REASON_PAYMENT_WINDOW_EXPIRED,
        WithdrawRegistrationPayable::REASON_REGISTRATION_CANCELLED,
        CancelOrderForUnpaidReversal::REASON_REVERSAL_UNPAID,
        CancelUnpaidOrder::REASON_CANCELLED_UNPAID,
        // D-CHK-01: an abandoned checkout is called off unpaid like a lapsed
        // window, under its own reason.
        AbandonedCheckouts::REASON,
    ];

    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(OrderCancelled $event): void
    {
        if (! in_array($event->reasonCode, self::RELEASING_REASONS, true)) {
            return;
        }

        $this->dispatcher->as(Actor::system('commerce:coupons'))
            ->dispatch(ReleaseCouponRedemptions::class, $event->orderId, $event->reasonCode);
    }
}
