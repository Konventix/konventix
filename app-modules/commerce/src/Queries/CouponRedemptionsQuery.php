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
 * One coupon's redemptions, newest first, with the code's text as `code`
 * (coupons spec §9 "Redemptions tab"). Shared with the Token API (Task 14).
 *
 * @implements Query<CouponRedemption>
 */
final class CouponRedemptionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var Coupon $coupon */
        $coupon = $arguments[0];

        return CouponRedemption::withoutBrandScope()
            ->where('brand_id', $coupon->brand_id)
            ->where('coupon_id', $coupon->getKey())
            ->select('coupon_redemptions.*')
            ->addSelect(['code' => CouponCode::withoutBrandScope()
                ->select('code')
                ->whereColumn('coupon_codes.id', 'coupon_redemptions.coupon_code_id')
                ->limit(1)])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }
}
