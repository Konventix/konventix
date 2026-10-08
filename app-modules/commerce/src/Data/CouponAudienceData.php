<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\CouponAudienceRule;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One "who" of a coupon (coupons spec D-CPN-06): belongs to, or was checked in at, an event. */
#[TypeScript]
final class CouponAudienceData extends Data
{
    public function __construct(
        public readonly CouponAudienceRule $rule,
        #[Ulid]
        public readonly string $eventId,
    ) {}
}
