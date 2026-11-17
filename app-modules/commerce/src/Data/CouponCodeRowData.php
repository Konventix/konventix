<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One code on the coupon's codes tab (coupons spec §9). `ownerName` null = anonymous, or an owner beyond the console's reach. */
#[TypeScript]
final class CouponCodeRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly bool $personal,
        public readonly ?string $ownerName,
        public readonly ?string $ownerUsername,
        public readonly ?string $ownerEmail,
        public readonly ?int $maxUses,
        public readonly int $uses,
        public readonly bool $disabled,
    ) {}
}
