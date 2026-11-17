<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One use on the coupon's redemptions tab (coupons spec §9). */
#[TypeScript]
final class CouponRedemptionRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly ?string $payerName,
        public readonly ?string $payerUsername,
        public readonly ?string $orderId,
        public readonly ?string $orderUrl,
        public readonly string $discountGross,
        public readonly string $currency,
        public readonly string $state,
        public readonly ?string $releasedReason,
        public readonly string $createdAt,
        public readonly bool $canGiveBack,
    ) {}
}
