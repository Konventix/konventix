<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Coupons\CouponSummary;
use Konventix\Commerce\Models\CouponCode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A personal code offered under "Available for you" (D-CPN-08): offered,
 * never applied by itself. `validUntil` is the coupon's end, ISO 8601, or
 * null for an open-ended one.
 */
#[TypeScript]
final class AvailableCouponData extends Data
{
    public function __construct(
        public readonly string $code,
        public readonly string $name,
        public readonly string $summary,
        public readonly ?string $validUntil,
    ) {}

    /** `$code->coupon` must be loaded (`availablePersonalCodes()` loads it). */
    public static function ofCode(CouponCode $code, string $currency): self
    {
        return new self(
            code: $code->code,
            name: $code->coupon->name,
            summary: CouponSummary::of($code->coupon, $currency),
            validUntil: $code->coupon->ends_at?->toIso8601String(),
        );
    }
}
