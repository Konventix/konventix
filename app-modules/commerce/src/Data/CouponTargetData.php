<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\CouponTargetKind;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One "what" of a coupon (coupons spec D-CPN-05): a kind and a plain ULID (ADR-0014). */
#[TypeScript]
final class CouponTargetData extends Data
{
    public function __construct(
        public readonly CouponTargetKind $kind,
        #[Ulid]
        public readonly string $targetId,
    ) {}
}
