<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Data\CalculatedLineData;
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
 *
 * **Deposits (D-COM-26)** ride beside the goods: `calculation->lines` holds
 * the goods lines first, in cart order, and then one line per entry of
 * `depositKeys` (the cart line ids that carry a deposit, in the order their
 * deposit lines follow). `depositGross` is each deposit line's gross, keyed
 * by the cart line it belongs to. A deposit is never discounted.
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
     * @param  list<string>  $depositKeys  cart line ids with a deposit, in the order their lines follow the goods in the calculation
     * @param  array<string, numeric-string>  $depositGross  cart line id => the gross of its deposit line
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
        public array $depositKeys = [],
        public array $depositGross = [],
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

    /**
     * The calculated deposit line of a goods line (D-COM-26), or null when
     * the line carries none: its per-unit net, tax and gross as the order
     * will snapshot them.
     */
    public function depositLineFor(string $cartLineId): ?CalculatedLineData
    {
        $offset = array_search($cartLineId, $this->depositKeys, true);

        if ($offset === false) {
            return null;
        }

        return $this->calculation->lines[count($this->lines) + $offset] ?? null;
    }

    /** A cart with lines that costs nothing (spec §8) — Task 5 settles it without a provider. */
    public function isZeroTotal(): bool
    {
        return $this->lines !== [] && bccomp($this->calculation->totalGross, '0', 2) === 0;
    }
}
