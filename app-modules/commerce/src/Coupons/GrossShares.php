<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Tax\TaxCalculator;

/**
 * Shares one line's gross reduction out over the coupons that caused it
 * (ADR-0079). The cart's per-code rows, the reservation's per-code gross and
 * the order's `order_line_discounts` all come from here, so the three agree
 * to the cent.
 *
 * The split is cumulative: the i-th share is
 * `round(R × Σ₁..ᵢ net ÷ D) − round(R × Σ₁..ᵢ₋₁ net ÷ D)` with D the sum of
 * the net allowances, bcmath at the calculator's scale and half-up to cents
 * exactly as `TaxCalculator` rounds. Shares are therefore never negative
 * (the cumulative sums only grow), a coupon with no allowance gets 0.00, and
 * they add up to R exactly, with no "last one takes the rest" that could
 * come out below zero.
 */
final class GrossShares
{
    /**
     * @param  numeric-string  $reductionGross  the line's list gross minus its final gross
     * @param  array<string, numeric-string>  $netByKey  net allowance per coupon, in application order
     * @return array<string, numeric-string> the same keys, each coupon's gross share
     */
    public static function split(string $reductionGross, array $netByKey): array
    {
        $total = '0';

        foreach ($netByKey as $net) {
            $total = bcadd($total, $net, TaxCalculator::SCALE);
        }

        $shares = [];
        $running = '0';
        $roundedBefore = '0.00';

        foreach ($netByKey as $key => $net) {
            $running = bcadd($running, $net, TaxCalculator::SCALE);
            $roundedNow = bccomp($total, '0', TaxCalculator::SCALE) === 0
                ? '0.00'
                : bcround(bcdiv(bcmul($reductionGross, $running, TaxCalculator::SCALE), $total, TaxCalculator::SCALE), 2);

            $shares[$key] = bcsub($roundedNow, $roundedBefore, 2);
            $roundedBefore = $roundedNow;
        }

        return $shares;
    }
}
