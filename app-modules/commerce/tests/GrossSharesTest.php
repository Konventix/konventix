<?php

declare(strict_types=1);

use Konventix\Commerce\Coupons\GrossShares;

/**
 * The one cumulative split of a line's gross reduction over its coupons
 * (ADR-0079): monotone, never negative, summing to exactly the reduction.
 */
it('gives a single coupon the whole reduction', function (): void {
    expect(GrossShares::split('5.95', ['a' => '5.00']))->toBe(['a' => '5.95']);
});

it('shares a reduction over four coupons without a negative row', function (): void {
    // R = 7.01 over nets 0.01 / 0.01 / 0.01 / 5.88 (D = 5.91):
    //   cumulative 7.01 × 0.01 ÷ 5.91 = 0.0118 → 0.01; × 0.02 → 0.0237 → 0.02;
    //   × 0.03 → 0.0355 → 0.04; × 5.91 → 7.01.  Shares 0.01 / 0.01 / 0.02 / 6.97.
    $shares = GrossShares::split('7.01', ['a' => '0.01', 'b' => '0.01', 'c' => '0.01', 'd' => '5.88']);

    expect($shares)->toBe(['a' => '0.01', 'b' => '0.01', 'c' => '0.02', 'd' => '6.97']);
});

it('answers 0.00 for a coupon whose cumulative share does not move a cent', function (): void {
    // R = 0.49 over nets 6.49 and 0.01 at D = 6.50: 0.49 × 6.49 ÷ 6.50 = 0.4892 → 0.49; the rest 0.00.
    expect(GrossShares::split('0.49', ['big' => '6.49', 'tiny' => '0.01']))->toBe(['big' => '0.49', 'tiny' => '0.00']);
});

it('answers nothing to share when there is no allowance', function (): void {
    expect(GrossShares::split('0.00', ['a' => '0.00', 'b' => '0.00']))->toBe(['a' => '0.00', 'b' => '0.00'])
        ->and(GrossShares::split('0.00', []))->toBe([]);
});

it('adds up to the reduction and never goes negative, over a sweep of lines', function (): void {
    $nets = ['0.01', '0.02', '0.07', '0.33', '1.00', '6.49', '19.99'];

    foreach ($nets as $first) {
        foreach ($nets as $second) {
            foreach (['0.01', '0.50', '1.90'] as $third) {
                foreach (['0.01', '0.05', '0.99', '7.14', '38.50'] as $reduction) {
                    $shares = GrossShares::split($reduction, ['a' => $first, 'b' => $second, 'c' => $third, 'd' => '0.01']);

                    $sum = '0.00';

                    foreach ($shares as $share) {
                        expect(bccomp($share, '0.00', 2))->toBeGreaterThanOrEqual(0);
                        $sum = bcadd($sum, $share, 2);
                    }

                    expect($sum)->toBe($reduction);
                }
            }
        }
    }
});
