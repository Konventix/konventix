<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\CouponCode;
use Spatie\LaravelData\Data;

/**
 * One code of a coupon (#744). `ownerUserId` is set for a personal code: the
 * list names whose code it is, so it is a personal-data read. `uses` needs the
 * `uses_count` `CouponCodesQuery` selects.
 */
final class CommerceCouponCodeData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $code,
        public readonly ?string $ownerUserId,
        public readonly ?int $maxUses,
        public readonly int $uses,
        public readonly bool $disabled,
    ) {}

    public static function ofModel(CouponCode $code): self
    {
        return new self(
            id: (string) $code->getKey(),
            code: $code->code,
            ownerUserId: $code->owner_user_id === null ? null : (string) $code->owner_user_id,
            maxUses: $code->max_uses,
            uses: (int) $code->getAttribute('uses_count'),
            disabled: $code->disabled_at !== null,
        );
    }
}
