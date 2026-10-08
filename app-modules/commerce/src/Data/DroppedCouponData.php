<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\CouponRefusal;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A code `CartPricing` took off the cart because it stopped applying, and
 * why (spec §6) — shown once, on the render that dropped it.
 */
#[TypeScript]
final class DroppedCouponData extends Data
{
    public function __construct(
        public readonly string $code,
        public readonly string $reason,
    ) {}

    public static function ofDropped(string $code, CouponRefusal $refusal): self
    {
        return new self(code: $code, reason: $refusal->message());
    }
}
