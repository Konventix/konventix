<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\Coupon;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Switches a coupon back on (coupons spec §9). An archived coupon stays archived — and stays off.
 */
final class EnableCoupon implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(Coupon $coupon): Coupon
    {
        if ($coupon->archived_at === null && $coupon->disabled_at !== null) {
            $coupon->forceFill(['disabled_at' => null])->save();
            CommerceActionRecorded::dispatch('commerce.coupon.enabled', (string) $coupon->getKey(), (string) $coupon->brand_id);
        }

        return $coupon;
    }
}
