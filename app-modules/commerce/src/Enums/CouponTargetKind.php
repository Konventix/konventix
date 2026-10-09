<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * What a coupon applies to (spec D-CPN-05). `coupon_targets.target_id` is
 * a plain ULID of the named kind — no foreign key, two of the four live in
 * other modules (ADR-0014). The values match Platform `TargetDirectory`
 * kinds (`event`, `registration_type`; Commerce registers `product` and
 * `product_variant` in Task 10). No row at all means every line of the
 * brand.
 */
enum CouponTargetKind: string
{
    case Event = 'event';
    case RegistrationType = 'registration_type';
    case Product = 'product';
    case ProductVariant = 'product_variant';
}
