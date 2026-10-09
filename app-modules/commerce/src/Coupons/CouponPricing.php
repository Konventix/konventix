<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

/**
 * `CouponPricer`'s answer: per line, per coupon, the discount net. A line
 * without an allocation is undiscounted; the sum per line is what
 * `TaxCalculator` takes as `discount_net`.
 */
final readonly class CouponPricing
{
    /**
     * @param  list<CouponAllocation>  $allocations
     */
    public function __construct(public array $allocations) {}

    /**
     * @return numeric-string
     */
    public function discountNetFor(string $lineKey): string
    {
        $sum = '0.00';

        foreach ($this->allocations as $allocation) {
            if ($allocation->lineKey === $lineKey) {
                $sum = bcadd($sum, $allocation->discountNet, 2);
            }
        }

        return $sum;
    }

    /**
     * @return numeric-string
     */
    public function discountNetForCoupon(string $couponId): string
    {
        $sum = '0.00';

        foreach ($this->allocations as $allocation) {
            if ($allocation->couponId === $couponId) {
                $sum = bcadd($sum, $allocation->discountNet, 2);
            }
        }

        return $sum;
    }

    public function isEmpty(): bool
    {
        return $this->allocations === [];
    }
}
