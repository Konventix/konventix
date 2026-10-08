<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * One coupon's codes with their uses (reserved + spent, spec §5) as
 * `uses_count`. The coupon was found through `CouponQuery`, inside the
 * console scope; the brand is restated so a code can never leak across.
 *
 * @implements Query<CouponCode>
 */
final class CouponCodesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var Coupon $coupon */
        $coupon = $arguments[0];

        return CouponCode::withoutBrandScope()
            ->where('brand_id', $coupon->brand_id)
            ->where('coupon_id', $coupon->getKey())
            ->select('coupon_codes.*')
            ->addSelect(['uses_count' => CouponRedemption::withoutBrandScope()
                ->counting()
                ->selectRaw('count(*)')
                ->whereColumn('coupon_redemptions.coupon_code_id', 'coupon_codes.id')]);
    }
}
