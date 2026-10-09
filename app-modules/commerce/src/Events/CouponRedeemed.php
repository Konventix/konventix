<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

/**
 * A coupon use was spent: the order it was reserved on is paid (spec §7,
 * `commerce/SPEC.md` public contract; replaces the never-built
 * `VoucherRedeemed`). Scalars only (ADR-0004); amounts are decimal strings.
 */
final readonly class CouponRedeemed
{
    public function __construct(
        public string $couponId,
        public string $couponCodeId,
        public string $redemptionId,
        public string $orderId,
        public string $brandId,
        public string $discountNet,
        public string $discountGross,
        public string $currency,
        public string $redeemedAt,
    ) {}
}
