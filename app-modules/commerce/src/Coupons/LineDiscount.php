<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

/**
 * One coupon's allowance on one order line (D-CPN-09): a row of
 * `order_line_discounts` with the code that granted it. Amounts are
 * decimal strings.
 */
final readonly class LineDiscount
{
    /**
     * @param  numeric-string  $discountNet
     * @param  numeric-string  $discountGross
     */
    public function __construct(
        public string $orderLineId,
        public string $redemptionId,
        public string $code,
        public string $discountNet,
        public string $discountGross,
    ) {}
}
