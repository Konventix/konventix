<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Models\Coupon;

/**
 * A coupon's discount in one short phrase — "15 % off", "5.00 EUR off
 * each" — for the cart's "Available for you", and later the console list,
 * the coupon mail and My coupons. An amount is in the line's basis, which on
 * every cart line is gross (R8).
 */
final class CouponSummary
{
    public static function of(Coupon $coupon, string $currency): string
    {
        $value = (string) $coupon->value;

        return match ($coupon->kind) {
            CouponKind::Percent => __(':percent % off', ['percent' => self::withoutTrailingZeros($value)]),
            CouponKind::AmountPerUnit => __(':amount :currency off each', ['amount' => $value, 'currency' => $currency]),
            CouponKind::AmountPerOrder => __(':amount :currency off your order', ['amount' => $value, 'currency' => $currency]),
            CouponKind::TargetPrice => __('for :amount :currency each', ['amount' => $value, 'currency' => $currency]),
        };
    }

    /** "15.00" → "15", "12.50" → "12.5" — a percentage reads without padding. */
    private static function withoutTrailingZeros(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
