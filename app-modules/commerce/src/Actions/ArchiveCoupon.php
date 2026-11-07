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
 * Takes a coupon out of the index (coupons spec §4 `archived_at`). Archiving switches it off as well; its codes and redemptions stay for the books.
 */
final class ArchiveCoupon implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
        $coupon->forceFill([
            'archived_at' => $coupon->archived_at ?? now(),
            'disabled_at' => $coupon->disabled_at ?? now(),
        ])->save();
        CommerceActionRecorded::dispatch('commerce.coupon.archived', (string) $coupon->getKey(), (string) $coupon->brand_id);

        return $coupon;
    }
}
