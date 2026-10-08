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
    /**
     * The English catalogue key and its values, so a mail template can
     * translate it in the recipient's locale (`{{ __($text, $replace) }}`);
     * `of()` translates it in the current one.
     *
     * @return array{text: string, replace: array<string, string>}
     */
    public static function sentence(Coupon $coupon, string $currency): array
    {
        $value = (string) $coupon->value;

        return match ($coupon->kind) {
            CouponKind::Percent => ['text' => ':percent % off', 'replace' => ['percent' => self::withoutTrailingZeros($value)]],
            CouponKind::AmountPerUnit => ['text' => ':amount :currency off each', 'replace' => ['amount' => $value, 'currency' => $currency]],
            CouponKind::AmountPerOrder => ['text' => ':amount :currency off your order', 'replace' => ['amount' => $value, 'currency' => $currency]],
            CouponKind::TargetPrice => ['text' => 'for :amount :currency each', 'replace' => ['amount' => $value, 'currency' => $currency]],
        };
    }

    public static function of(Coupon $coupon, string $currency): string
    {
        $sentence = self::sentence($coupon, $currency);

        return __($sentence['text'], $sentence['replace']);
    }

    /** "15.00" → "15", "12.50" → "12.5" — a percentage reads without padding. */
    private static function withoutTrailingZeros(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
