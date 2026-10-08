<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;

/**
 * The `commerce.coupon-issued` payload (coupons spec §10). `summary` is the
 * English catalogue sentence and `summaryValues` its placeholders, so the
 * template translates it in the recipient's locale
 * (`{{ __($summary, $summaryValues) }}`, TemplateOverrideGuard's allowed
 * shape). `validUntil` is already formatted in the brand's zone and the
 * operator's date format; null = no end. `url` is the absolute "My coupons"
 * page on the brand's host — the in-app and push click target too — or
 * null while that page does not exist.
 */
final class CouponIssuedMailData extends Data
{
    /**
     * @param  array<string, string>  $summaryValues
     */
    public function __construct(
        public readonly string $recipientName,
        public readonly string $couponName,
        public readonly string $summary,
        public readonly array $summaryValues,
        public readonly string $code,
        public readonly ?string $validUntil,
        public readonly ?string $url,
    ) {}
}
