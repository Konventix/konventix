<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Actions\ReleaseCouponRedemptions;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\WaitlistOfferExpired;

/**
 * Spec §6, ruling R3: a waitlist entry's codes (reserved at `JoinWaitlist`,
 * Task 9) come back when its offer expires — the only way an entry ends
 * without converting today (`WaitlistState::Withdrawn` has no producer).
 */
final class ReleaseCouponRedemptionsOnWaitlistOfferExpired
{
    public function __construct(private readonly ActionDispatcher $dispatcher) {}

    public function handle(WaitlistOfferExpired $event): void
    {
        $this->dispatcher->as(Actor::system('commerce:coupons'))->dispatch(
            ReleaseCouponRedemptions::class,
            $event->waitlistEntryId,
            'waitlist_offer_expired',
            ReleaseCouponRedemptions::HOLDER_WAITLIST_ENTRY,
        );
    }
}
