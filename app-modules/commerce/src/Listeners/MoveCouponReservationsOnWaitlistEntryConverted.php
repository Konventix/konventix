<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\MoveWaitlistCouponReservations;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\WaitlistEntryConverted;

/**
 * Coupons spec §6: an invoice-type waitlist entry's codes move to the
 * registration it converted into. Synchronous on purpose — the conversion
 * requests settlement right after emitting this, inside the same
 * transaction, and the order must find the reservation.
 */
final class MoveCouponReservationsOnWaitlistEntryConverted
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
    ) {}

    public function handle(WaitlistEntryConverted $event): void
    {
        $this->dispatcher->as(Actor::system('commerce:waitlist-converted'))
            ->dispatch(MoveWaitlistCouponReservations::class, $event->brandId, $event->waitlistEntryId, $event->registrationId);
    }
}
