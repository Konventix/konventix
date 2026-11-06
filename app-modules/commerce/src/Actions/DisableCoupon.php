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
 * Switches a coupon off (coupons spec §9): no code of it validates any more.
 * Reservations already made stand — the lifecycle (Task 6) settles them.
 * Idempotent: an already switched-off coupon keeps its first timestamp.
 */
final class DisableCoupon implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        if ($coupon->disabled_at === null) {
            $coupon->forceFill(['disabled_at' => now()])->save();
            CommerceActionRecorded::dispatch('commerce.coupon.disabled', (string) $coupon->getKey(), (string) $coupon->brand_id);
        }

        return $coupon;
    }
}
