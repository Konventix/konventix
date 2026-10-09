<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * A coupon use came back (spec §7, D-CPN-10): the order never got paid, was
 * refunded whole or cancelled after a reversal, the registration or waitlist
 * entry holding it ended, or an operator gave it back. `orderId` is null for
 * a reservation released before any order existed. `reason` is the trigger's
 * own reason code, or the operator's text for a give-back.
 */
final readonly class CouponRedemptionReleased
{
    public function __construct(
        public string $couponId,
        public string $couponCodeId,
        public string $redemptionId,
        public ?string $orderId,
        public string $brandId,
        public string $discountNet,
        public string $discountGross,
        public string $currency,
        public string $releasedAt,
        public string $reason,
    ) {}
}
