<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Data\TaxCalculationData;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\CouponCode;

/**
 * A cart as it would be charged now (ADR-0079): the calculation with every
 * line's coupon allowance, the pricing behind it, the codes still valid in
 * the order they were applied, the codes `CartPricing` just dropped (and
 * why), and the list-price subtotal before any coupon.
 *
 * The gross figures exist for the buyer's money block (spec §11): one row
 * per code, adding up to subtotal − total to the cent — each line's gross
 * reduction is shared out by coupon at the line's rate, the last coupon on
 * the line taking the rounding rest.
 */
final readonly class PricedCart
{
    /**
     * @param  list<CouponCode>  $appliedCodes
     * @param  list<array{code: string, refusal: CouponRefusal}>  $dropped
     * @param  numeric-string  $subtotalGross
     * @param  list<PricedLine>  $lines
     * @param  array<string, numeric-string>  $listLineGross  cart line id => line gross at list price
     * @param  array<string, array<string, numeric-string>>  $discountGross  coupon id => cart line id => gross reduction
     */
    public function __construct(
        public TaxCalculationData $calculation,
        public CouponPricing $pricing,
        public array $appliedCodes,
        public array $dropped,
        public string $subtotalGross,
        public array $lines = [],
        public array $listLineGross = [],
        public array $discountGross = [],
    ) {}

    /**
     * @return numeric-string
     */
    public function discountGrossForCoupon(string $couponId): string
    {
        $sum = '0.00';

        foreach ($this->discountGross[$couponId] ?? [] as $gross) {
            $sum = bcadd($sum, $gross, 2);
        }

        return $sum;
    }

    /**
     * @return numeric-string
     */
    public function discountGrossFor(string $couponId, string $lineKey): string
    {
        return $this->discountGross[$couponId][$lineKey] ?? '0.00';
    }

    /** A cart with lines that costs nothing (spec §8) — Task 5 settles it without a provider. */
    public function isZeroTotal(): bool
    {
        return $this->lines !== [] && bccomp($this->calculation->totalGross, '0', 2) === 0;
    }
}
