<?php

declare(strict_types=1);

use Konventix\Commerce\Coupons\CouponSummary;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Models\Coupon;

/**
 * The coupon phrase writes its amounts and percentages for the reader's
 * locale (ADR-0068 §6): the catalogue keys keep their placeholders, only what
 * fills them changes.
 */
function couponSummaryOf(CouponKind $kind, string $value): Coupon
{
    return (new Coupon)->forceFill(['kind' => $kind, 'value' => $value]);
}

it('formats an amount for the locale', function (string $locale, string $amount): void {
    $sentence = CouponSummary::sentence(couponSummaryOf(CouponKind::AmountPerUnit, '5.00'), 'EUR', $locale);

    expect($sentence['replace'])->toBe(['amount' => $amount, 'currency' => '€']);
})->with([
    'de' => ['de', '5,00'],
    'en' => ['en', '5.00'],
]);

it('reads a percentage without padding, with the locale\'s separator', function (string $locale, string $percent): void {
    expect(CouponSummary::sentence(couponSummaryOf(CouponKind::Percent, '12.50'), 'EUR', $locale)['replace'])->toBe(['percent' => $percent]);
})->with([
    'de' => ['de', '12,5'],
    'en' => ['en', '12.5'],
]);

it('translates the whole phrase in the current locale', function (): void {
    app()->setLocale('de');

    expect(CouponSummary::of(couponSummaryOf(CouponKind::AmountPerOrder, '5.00'), 'EUR'))->toBe('5,00 € Rabatt auf deine Bestellung')
        ->and(CouponSummary::of(couponSummaryOf(CouponKind::Percent, '12.50'), 'EUR'))->toBe('12,5 % Rabatt');
});
