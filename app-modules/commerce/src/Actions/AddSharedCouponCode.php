<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CommerceActionRecorded;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * A code the organiser types — "SOMMERLAN", printed on a flyer or said on
 * stage (coupons spec §9). Normalised as every entry point normalises
 * (`CouponCode::normalize()`), 4–32 letters, digits or dashes, unique per
 * brand. Optional own limit on top of the coupon's.
 */
final class AddSharedCouponCode implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Coupon $coupon, string $code, ?int $maxUses): CouponCode
    {
        $normalized = CouponCode::normalize($code);

        if (preg_match('/^[A-Z0-9][A-Z0-9-]{3,31}$/', $normalized) !== 1) {
            throw ValidationException::withMessages(['code' => __('A code has 4 to 32 letters, digits or dashes.')]);
        }

        if ($maxUses !== null && $maxUses < 1) {
            throw ValidationException::withMessages(['maxUses' => __('Leave empty for no limit, or allow at least one use.')]);
        }

        if ($coupon->archived_at !== null) {
            throw ValidationException::withMessages(['code' => __('An archived coupon takes no new codes.')]);
        }

        return DB::transaction(function () use ($coupon, $normalized, $maxUses): CouponCode {
            $taken = CouponCode::withoutBrandScope()
                ->where('brand_id', $coupon->brand_id)
                ->where('code', $normalized)
                ->lockForUpdate()
                ->exists();

            if ($taken) {
                throw ValidationException::withMessages(['code' => __('This code is already in use at this brand.')]);
            }

            $model = (new CouponCode)->forceFill([
                'brand_id' => $coupon->brand_id,
                'coupon_id' => $coupon->getKey(),
                'code' => $normalized,
                'owner_user_id' => null,
                'max_uses' => $maxUses,
                'disabled_at' => null,
            ]);
            $model->save();
            CommerceActionRecorded::dispatch('commerce.coupon-code.added', (string) $model->getKey(), (string) $coupon->brand_id, ['coupon_id' => (string) $coupon->getKey()]);

            return $model;
        });
    }
}
