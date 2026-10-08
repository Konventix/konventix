<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\ReleaseCouponRedemptions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\RegistrationCancelled;
use Konventix\Registration\Events\RegistrationRejected;

/**
 * Spec §6: an invoice-type registration rejected or cancelled before it has
 * an order releases the codes reserved at submission (Task 9). Once an order
 * carries them, `WithdrawRegistrationPayable` cancels that order and
 * `ReleaseCouponRedemptionsOnOrderCancelled` takes over.
 */
final class ReleaseCouponRedemptionsOnRegistrationEnded
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(RegistrationCancelled|RegistrationRejected $event): void
    {
        $this->dispatcher->as(Actor::system('commerce:coupons'))->dispatch(
            ReleaseCouponRedemptions::class,
            $event->registrationId,
            $event instanceof RegistrationCancelled ? 'registration_cancelled' : 'registration_rejected',
            ReleaseCouponRedemptions::HOLDER_REGISTRATION,
        );
    }
}
