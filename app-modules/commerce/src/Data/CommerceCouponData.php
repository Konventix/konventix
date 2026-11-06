<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponTarget;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;

/**
 * A coupon as the token API answers it (coupons spec §6, #440, #744): one
 * shape for the list, the show, the create/update and the state changes.
 * `status` says `disabled` for a coupon switched off.
 */
final class CommerceCouponData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $kind,
        public readonly string $value,
        public readonly bool $combinable,
        public readonly ?string $startsAt,
        public readonly ?string $endsAt,
        public readonly ?string $minOrderGross,
        public readonly ?int $maxUses,
        public readonly ?int $maxUsesPerPerson,
        public readonly ?int $maxUnitsPerOrder,
        public readonly string $status,
        public readonly int $uses,
        /** @var list<CouponTargetData> */
        #[DataCollectionOf(CouponTargetData::class)]
        public readonly array $targets,
        /** @var list<CouponAudienceData> */
        #[DataCollectionOf(CouponAudienceData::class)]
        public readonly array $audiences,
    ) {}

    /** The coupon must carry `uses_count` (`CouponQuery`/`CouponsQuery` add it) and its targets and audiences. */
    public static function ofModel(Coupon $coupon): self
    {
        return new self(
            id: (string) $coupon->getKey(),
            name: $coupon->name,
            kind: $coupon->kind->value,
            value: (string) $coupon->value,
            combinable: (bool) $coupon->combinable,
            startsAt: $coupon->starts_at->toIso8601String(),
            endsAt: $coupon->ends_at?->toIso8601String(),
            minOrderGross: $coupon->min_order_gross === null ? null : (string) $coupon->min_order_gross,
            maxUses: $coupon->max_uses,
            maxUsesPerPerson: $coupon->max_uses_per_person,
            maxUnitsPerOrder: $coupon->max_units_per_order,
            status: match ($status = CouponStatus::of($coupon, now())) {
                CouponStatus::SwitchedOff => 'disabled',
                default => $status->value,
            },
            uses: (int) $coupon->getAttribute('uses_count'),
            targets: array_values($coupon->targets->map(static fn (CouponTarget $target): CouponTargetData => new CouponTargetData($target->kind, (string) $target->target_id))->all()),
            audiences: array_values($coupon->audiences->map(static fn (CouponAudience $audience): CouponAudienceData => new CouponAudienceData($audience->rule, (string) $audience->event_id))->all()),
        );
    }
}
