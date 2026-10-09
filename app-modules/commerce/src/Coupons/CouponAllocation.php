<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

/**
 * What one coupon takes off one line, net, in cents (D-CPN-09). The
 * placement writes one `order_line_discounts` row per allocation (Task 5).
 */
final readonly class CouponAllocation
{
    /**
     * @param  numeric-string  $discountNet
     */
    public function __construct(
        public string $couponId,
        public string $lineKey,
        public string $discountNet,
    ) {}
}
