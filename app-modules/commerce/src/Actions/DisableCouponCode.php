<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Switches one code off (coupons spec §9) — a leaked flyer code, a personal
 * code issued by mistake. The coupon and its other codes stay usable.
 */
final class DisableCouponCode implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(CouponCode $code): CouponCode
    {
        if ($code->disabled_at === null) {
            $code->forceFill(['disabled_at' => now()])->save();
            CommerceActionRecorded::dispatch('commerce.coupon-code.disabled', (string) $code->getKey(), (string) $code->brand_id, ['coupon_id' => (string) $code->coupon_id]);
        }

        return $code;
    }
}
