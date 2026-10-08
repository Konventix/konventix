<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Tax\TaxCalculator;
use LogicException;

/**
 * The one coupon arithmetic (ADR-0079, spec §5): the cart, the confirm
 * step, the invoice-type preview and every order placement call this and
 * nothing else. Pure — lines and already-validated coupons in, per-line
 * discounts out; no query, no clock. Whether a code may be used at all is
 * `ValidateCouponCode`'s question, asked before this.
 *
 * Rules, by the spec's numbers:
 *  1. per line, target price → percent → amount per unit → amount per
 *     order; within a kind, the order the codes were applied in;
 *  2. a target price lowers a unit to the target, never raises it;
 *  3. percent compounds — it is taken off what the unit costs by then;
 *  4. an amount per order is split across eligible lines in proportion to
 *     what they still cost, the rounding cents to the largest remainders
 *     (ties: the higher line amount, then the lower position);
 *  5. a line never goes below zero, and an unusable rest is lost;
 *  6. `max_units_per_order` takes the units with the highest list price
 *     first, then by line position;
 *  8. an amount (and a target price) is gross on a gross-displayed line
 *     and net on a net-displayed one, converted at the line's rate;
 *  9. a zero rate (§19, reverse charge) makes gross and net the same — no
 *     special case. (Rule 7, the minimum order, is a validation rule.)
 *
 * bcmath at `TaxCalculator::SCALE` throughout, units tracked one by one so
 * a cap can discount some units of a line and not others; each coupon's
 * total on a line is rounded half-up to cents once, at the end.
 */
final class CouponPricer
{
    private const int SCALE = TaxCalculator::SCALE;

    /** Rule 1's order, by `CouponKind` value. */
    private const array RANK = [
        'target_price' => 0,
        'percent' => 1,
        'amount_per_unit' => 2,
        'amount_per_order' => 3,
    ];

    /**
     * @param  list<PricedLine>  $lines
     * @param  list<Coupon>  $coupons  valid coupons in the order they were applied, `targets` loaded
     */
    public function price(array $lines, array $coupons): CouponPricing
    {
        /** @var array<string, array<int, numeric-string>> $units */
        $units = [];

        foreach ($lines as $line) {
            $units[$line->key] = array_fill(0, max(0, $line->quantity), bcadd($line->unitAmountNet, '0', self::SCALE));
        }

        /** @var array<string, array<string, numeric-string>> $raw coupon id => line key => discount at scale 4 */
        $raw = [];
        $ordered = $this->inApplicationOrder($coupons);

        foreach ($ordered as $coupon) {
            $eligible = array_values(array_filter(
                $lines,
                fn (PricedLine $line): bool => $line->quantity > 0 && $this->matches($coupon, $line->subject),
            ));

            if ($eligible === []) {
                continue;
            }

            $reductions = $coupon->kind === CouponKind::AmountPerOrder
                ? $this->perOrder((string) $coupon->value, $eligible, $units)
                : $this->perUnit($coupon, $eligible, $units);

            foreach ($reductions as [$key, $index, $amount]) {
                $units[$key][$index] = bcsub($units[$key][$index], $amount, self::SCALE);
                $raw[$coupon->id][$key] = bcadd($raw[$coupon->id][$key] ?? '0', $amount, self::SCALE);
            }
        }

        return new CouponPricing($this->rounded($lines, $ordered, $raw));
    }

    /**
     * Whether a coupon applies to a line (D-CPN-05): no targets means every
     * line of the brand; otherwise any one target naming the subject.
     */
    public function matches(Coupon $coupon, CouponSubject $subject): bool
    {
        if (! $coupon->relationLoaded('targets')) {
            throw new LogicException('CouponPricer needs the coupon\'s targets loaded; it never queries.');
        }

        if ($coupon->targets->isEmpty()) {
            return true;
        }

        return $coupon->targets->contains(static fn (CouponTarget $target): bool => match ($target->kind) {
            CouponTargetKind::Event => $subject->eventId !== null && $target->target_id === $subject->eventId,
            CouponTargetKind::RegistrationType => $subject->registrationTypeId !== null && $target->target_id === $subject->registrationTypeId,
            CouponTargetKind::Product => $subject->productId !== null && $target->target_id === $subject->productId,
            CouponTargetKind::ProductVariant => $subject->variantId !== null && $target->target_id === $subject->variantId,
        });
    }

    /**
     * Rule 1: by kind, stable within a kind.
     *
     * @param  list<Coupon>  $coupons
     * @return list<Coupon>
     */
    private function inApplicationOrder(array $coupons): array
    {
        $indexes = array_keys($coupons);

        usort($indexes, static fn (int $a, int $b): int => [self::RANK[$coupons[$a]->kind->value], $a] <=> [self::RANK[$coupons[$b]->kind->value], $b]);

        return array_map(static fn (int $index): Coupon => $coupons[$index], $indexes);
    }

    /**
     * Rules 2, 3 and 6 — target price, percent and amount per unit.
     *
     * @param  list<PricedLine>  $eligible
     * @param  array<string, array<int, numeric-string>>  $units
     * @return list<array{0: string, 1: int, 2: numeric-string}> line key, unit index, amount
     */
    private function perUnit(Coupon $coupon, array $eligible, array $units): array
    {
        /** @var list<array{0: PricedLine, 1: int}> $candidates */
        $candidates = [];

        foreach ($eligible as $line) {
            foreach (array_keys($units[$line->key]) as $index) {
                $candidates[] = [$line, $index];
            }
        }

        if ($coupon->max_units_per_order !== null) {
            usort($candidates, function (array $a, array $b): int {
                $byListPrice = bccomp($this->toBasis($b[0]->unitAmountNet, $b[0]), $this->toBasis($a[0]->unitAmountNet, $a[0]), self::SCALE);

                return $byListPrice !== 0 ? $byListPrice : [$a[0]->position, $a[1]] <=> [$b[0]->position, $b[1]];
            });

            $candidates = array_slice($candidates, 0, max(0, $coupon->max_units_per_order));
        }

        $value = (string) $coupon->value;
        $reductions = [];

        foreach ($candidates as [$line, $index]) {
            $current = $units[$line->key][$index];

            $reduction = match ($coupon->kind) {
                CouponKind::TargetPrice => $this->atLeastZero(bcsub($current, $this->toNet($value, $line), self::SCALE)),
                CouponKind::Percent => $this->atMost(bcdiv(bcmul($current, $value, self::SCALE), '100', self::SCALE), $current),
                CouponKind::AmountPerUnit => $this->atMost($this->toNet($value, $line), $current),
                CouponKind::AmountPerOrder => throw new LogicException('An amount per order is not a per-unit discount.'),
            };

            if (bccomp($reduction, '0', self::SCALE) > 0) {
                $reductions[] = [$line->key, $index, $reduction];
            }
        }

        return $reductions;
    }

    /**
     * Rules 4 and 5 — one amount for the whole order.
     *
     * @param  numeric-string  $amount
     * @param  list<PricedLine>  $eligible
     * @param  array<string, array<int, numeric-string>>  $units
     * @return list<array{0: string, 1: int, 2: numeric-string}>
     */
    private function perOrder(string $amount, array $eligible, array $units): array
    {
        /** @var list<array{line: PricedLine, net: numeric-string, basis: numeric-string}> $open */
        $open = [];
        $total = '0';

        foreach ($eligible as $line) {
            $net = array_reduce($units[$line->key], static fn (string $sum, string $unit): string => bcadd($sum, $unit, self::SCALE), '0');
            $basis = $this->toBasis($net, $line);

            if (bccomp($basis, '0', self::SCALE) > 0) {
                $open[] = ['line' => $line, 'net' => $net, 'basis' => $basis];
                $total = bcadd($total, $basis, self::SCALE);
            }
        }

        if ($open === []) {
            return [];
        }

        if (bccomp($amount, $total, self::SCALE) >= 0) {
            // Rule 5: the amount covers everything left — every eligible line
            // goes to zero and the rest is lost.
            $shares = array_map(static fn (array $entry): string => $entry['net'], $open);
        } else {
            $cents = (int) bcmul($amount, '100', 0);
            $floors = [];
            $ranking = [];
            $given = 0;

            foreach ($open as $i => $entry) {
                $exact = bcdiv(bcmul((string) $cents, $entry['basis'], self::SCALE), $total, self::SCALE);
                $floor = (int) bcdiv($exact, '1', 0);
                $floors[$i] = $floor;
                $given += $floor;
                $ranking[] = [$i, bcsub($exact, (string) $floor, self::SCALE)];
            }

            usort($ranking, static fn (array $a, array $b): int => bccomp($b[1], $a[1], self::SCALE)
                ?: bccomp($open[$b[0]]['basis'], $open[$a[0]]['basis'], self::SCALE)
                ?: $open[$a[0]]['line']->position <=> $open[$b[0]]['line']->position);

            foreach (array_slice($ranking, 0, $cents - $given) as [$i]) {
                $floors[$i]++;
            }

            $shares = [];

            foreach ($open as $i => $entry) {
                $share = $this->toNet(bcdiv((string) $floors[$i], '100', 2), $entry['line']);
                $shares[$i] = $this->atMost($share, $entry['net']);
            }
        }

        $reductions = [];

        foreach ($open as $i => $entry) {
            $left = $shares[$i];

            foreach ($units[$entry['line']->key] as $index => $unit) {
                if (bccomp($left, '0', self::SCALE) <= 0) {
                    break;
                }

                $take = $this->atMost($unit, $left);

                if (bccomp($take, '0', self::SCALE) > 0) {
                    $reductions[] = [$entry['line']->key, $index, $take];
                }

                $left = bcsub($left, $take, self::SCALE);
            }
        }

        return $reductions;
    }

    /**
     * Each coupon's total on a line, half-up to cents; the last coupon on a
     * line gives back a rounding cent that would take the line below zero
     * (backwards over the coupons with an amount left).
     *
     * @param  list<PricedLine>  $lines
     * @param  list<Coupon>  $ordered
     * @param  array<string, array<string, numeric-string>>  $raw
     * @return list<CouponAllocation>
     */
    private function rounded(array $lines, array $ordered, array $raw): array
    {
        $allocations = [];

        foreach ($lines as $line) {
            $listNet = bcround(bcmul($line->unitAmountNet, (string) $line->quantity, self::SCALE), 2);
            $onLine = [];
            $sum = '0.00';

            foreach ($ordered as $coupon) {
                if (! isset($raw[$coupon->id][$line->key])) {
                    continue;
                }

                $amount = bcround($raw[$coupon->id][$line->key], 2);
                $onLine[$coupon->id] = $amount;
                $sum = bcadd($sum, $amount, 2);
            }

            $excess = bcsub($sum, $listNet, 2);

            // Walk the excess back from the last coupon over those that still
            // have something to give, so no allocation goes below zero and the
            // allocations add up to exactly what the line could take.
            foreach (array_reverse($onLine, true) as $couponId => $amount) {
                if (bccomp($excess, '0', 2) <= 0) {
                    break;
                }

                $take = bccomp($amount, $excess, 2) < 0 ? $amount : $excess;
                $onLine[$couponId] = bcsub($amount, $take, 2);
                $excess = bcsub($excess, $take, 2);
            }

            foreach ($onLine as $couponId => $amount) {
                if (bccomp($amount, '0', 2) > 0) {
                    $allocations[] = new CouponAllocation($couponId, $line->key, $amount);
                }
            }
        }

        return $allocations;
    }

    /**
     * Rule 8: an amount in the line's basis, as net.
     *
     * @param  numeric-string  $amount
     * @return numeric-string
     */
    private function toNet(string $amount, PricedLine $line): string
    {
        return $line->display === 'gross'
            ? bcdiv(bcmul($amount, '100', self::SCALE), bcadd('100', $line->taxRate, self::SCALE), self::SCALE)
            : bcadd($amount, '0', self::SCALE);
    }

    /**
     * Rule 8 the other way: a net amount in the line's basis.
     *
     * @param  numeric-string  $net
     * @return numeric-string
     */
    private function toBasis(string $net, PricedLine $line): string
    {
        return $line->display === 'gross'
            ? bcdiv(bcmul($net, bcadd('100', $line->taxRate, self::SCALE), self::SCALE), '100', self::SCALE)
            : bcadd($net, '0', self::SCALE);
    }

    /**
     * @param  numeric-string  $amount
     * @return numeric-string
     */
    private function atLeastZero(string $amount): string
    {
        return bccomp($amount, '0', self::SCALE) > 0 ? $amount : '0';
    }

    /**
     * @param  numeric-string  $amount
     * @param  numeric-string  $ceiling
     * @return numeric-string
     */
    private function atMost(string $amount, string $ceiling): string
    {
        return bccomp($amount, $ceiling, self::SCALE) > 0 ? $ceiling : $amount;
    }
}
