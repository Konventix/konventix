<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One account the coupon recipient search offers (coupons spec §9): the user directory's hit, as the page reads it. */
#[TypeScript]
final class CouponRecipientHitData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $email,
        public readonly string $username,
    ) {}
}
