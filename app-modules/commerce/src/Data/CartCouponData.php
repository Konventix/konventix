<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\CouponCode;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One applied code in the cart's money block (spec §11): what it is called
 * and what it took off, gross. `id` is the `coupon_codes` id the remove
 * route takes.
 */
#[TypeScript]
final class CartCouponData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly string $name,
        public readonly string $discountGross,
    ) {}

    /** `$code->coupon` must be loaded (`ValidateCouponCode` loads it). */
    public static function ofCode(CouponCode $code, string $discountGross): self
    {
        return new self(
            id: (string) $code->getKey(),
            code: $code->code,
            name: $code->coupon->name,
            discountGross: $discountGross,
        );
    }
}
