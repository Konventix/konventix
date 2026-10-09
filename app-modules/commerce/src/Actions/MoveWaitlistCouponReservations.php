<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * A waitlist entry became a registration (coupons spec §6): the codes held
 * against the entry now belong to the registration, so the order placed for
 * it — now or at approval — prices them, and the registration-ended release
 * finds them. Reached only through `commerce:waitlist-converted`, which runs
 * before `SubmitRegistration` requests settlement.
 */
final class MoveWaitlistCouponReservations implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(string $brandId, string $waitlistEntryId, string $registrationId): int
    {
        return CouponRedemption::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('waitlist_entry_id', $waitlistEntryId)
            ->whereNull('registration_id')
            ->where('state', CouponRedemptionState::Reserved)
            ->update(['registration_id' => $registrationId, 'updated_at' => now()]);
    }
}
