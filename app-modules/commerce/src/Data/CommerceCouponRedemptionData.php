<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\CouponRedemption;
use Spatie\LaravelData\Data;

/** One use of a coupon code (coupons spec §7, #744): who, which order, how much, in what state. */
final class CommerceCouponRedemptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $couponCodeId,
        public readonly string $payerUserId,
        public readonly string $state,
        public readonly ?string $orderId,
        public readonly ?string $registrationId,
        public readonly string $discountNet,
        public readonly string $discountGross,
        public readonly string $currency,
        public readonly ?string $reservedAt,
        public readonly ?string $spentAt,
        public readonly ?string $releasedAt,
        public readonly ?string $releasedReason,
    ) {}

    public static function ofModel(CouponRedemption $redemption): self
    {
        return new self(
            id: (string) $redemption->getKey(),
            couponCodeId: (string) $redemption->coupon_code_id,
            payerUserId: (string) $redemption->payer_user_id,
            state: $redemption->state->value,
            orderId: $redemption->order_id,
            registrationId: $redemption->registration_id,
            discountNet: (string) $redemption->discount_net,
            discountGross: (string) $redemption->discount_gross,
            currency: $redemption->currency,
            reservedAt: $redemption->created_at?->toIso8601String(),
            spentAt: $redemption->spent_at?->toIso8601String(),
            releasedAt: $redemption->released_at?->toIso8601String(),
            releasedReason: $redemption->released_reason,
        );
    }
}
