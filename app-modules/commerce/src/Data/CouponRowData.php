<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One row of the coupon index (coupons spec §9). Instants are ISO 8601 with offset (#243). */
#[TypeScript]
final class CouponRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandName,
        public readonly string $summary,
        public readonly string $targets,
        public readonly ?string $audience,
        public readonly string $startsAt,
        public readonly ?string $endsAt,
        public readonly int $uses,
        public readonly ?int $maxUses,
        public readonly string $status,
        public readonly string $discountGrossSpent,
        public readonly string $currency,
    ) {}
}
