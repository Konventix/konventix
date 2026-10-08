<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Models\Coupon;
use Konventix\Platform\Locales\Locales;
use NumberFormatter;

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
     * `of()` translates it in the current one. The values are written for
     * `$locale` (the current one by default): German reads "5,00 €" and
     * "12,5 %", English "5.00 €" and "12.5 %" — the catalogue keys keep
     * their `:amount :currency` shape, only what fills them is localised.
     *
     * @return array{text: string, replace: array<string, string>}
     */
    public static function sentence(Coupon $coupon, string $currency, ?string $locale = null): array
    {
        $icu = app(Locales::class)->base($locale ?? app()->getLocale());
        $value = (string) $coupon->value;
        $amount = ['amount' => self::amount($value, $icu), 'currency' => self::currencySymbol($currency, $icu)];

        return match ($coupon->kind) {
            CouponKind::Percent => ['text' => ':percent % off', 'replace' => ['percent' => self::percent($value, $icu)]],
            CouponKind::AmountPerUnit => ['text' => ':amount :currency off each', 'replace' => $amount],
            CouponKind::AmountPerOrder => ['text' => ':amount :currency off your order', 'replace' => $amount],
            CouponKind::TargetPrice => ['text' => 'for :amount :currency each', 'replace' => $amount],
        };
    }

    public static function of(Coupon $coupon, string $currency): string
    {
        $sentence = self::sentence($coupon, $currency);

        return __($sentence['text'], $sentence['replace']);
    }

    /** "5.00" → "5,00" (de), "5.00" (en). */
    private static function amount(string $value, string $icu): string
    {
        $formatter = new NumberFormatter($icu, NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 2);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $formatted = $formatter->format((float) $value);

        return $formatted === false ? number_format((float) $value, 2) : $formatted;
    }

    /** "12.50" → "12,5" (de) — a percentage reads without padding. */
    private static function percent(string $value, string $icu): string
    {
        $formatter = new NumberFormatter($icu, NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, 0);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $formatted = $formatter->format((float) $value);

        return $formatted === false ? self::withoutTrailingZeros($value) : $formatted;
    }

    /** "EUR" → "€"; a code ICU does not know stays as the code. */
    private static function currencySymbol(string $currency, string $icu): string
    {
        $formatter = new NumberFormatter($icu, NumberFormatter::CURRENCY);
        $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
        $symbol = $formatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL);

        return $symbol === '' ? $currency : $symbol;
    }

    /** "15.00" → "15", "12.50" → "12.5" — a percentage reads without padding. */
    private static function withoutTrailingZeros(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
