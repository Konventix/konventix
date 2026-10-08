<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CouponRedemptionReleased;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * `reserved|spent → released` for everything one holder carries (spec §7):
 * an order (never paid, refunded whole, cancelled after a reversal), a
 * registration that ended before it had an order, a waitlist entry whose
 * offer expired. A registration or waitlist holder releases only rows with
 * no order yet — once an order carries them, the order's own fate decides.
 *
 * The row stays (audit, §147 AO for the order's sake); only its state,
 * reason and time change. System only (`commerce:coupons`). Brand comes from
 * the rows, never the context — the triggers run on the operator host, in a
 * queue worker, or inside a webhook.
 */
final class ReleaseCouponRedemptions implements AuthorizesRows, AuthorizingAction
{
    public const string HOLDER_ORDER = 'order_id';

    public const string HOLDER_REGISTRATION = 'registration_id';

    public const string HOLDER_WAITLIST_ENTRY = 'waitlist_entry_id';

    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(string $holderId, string $reason, string $holder = self::HOLDER_ORDER): int
    {
        if (! in_array($holder, [self::HOLDER_ORDER, self::HOLDER_REGISTRATION, self::HOLDER_WAITLIST_ENTRY], true)) {
            throw new InvalidArgumentException("Unknown redemption holder [{$holder}].");
        }

        return DB::transaction(function () use ($holderId, $reason, $holder): int {
            $rows = CouponRedemption::withoutBrandScope()
                ->where($holder, $holderId)
                ->when($holder !== self::HOLDER_ORDER, fn ($query) => $query->whereNull('order_id'))
                ->counting()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($rows as $redemption) {
                $redemption->forceFill([
                    'state' => CouponRedemptionState::Released,
                    'released_reason' => $reason,
                    'released_at' => now(),
                ])->save();

                event(self::releasedEvent($redemption));
            }

            return $rows->count();
        });
    }

    /** Shared with `GiveCouponUseBack`, so both transitions say the same thing. */
    public static function releasedEvent(CouponRedemption $redemption): CouponRedemptionReleased
    {
        return new CouponRedemptionReleased(
            couponId: (string) $redemption->coupon_id,
            couponCodeId: (string) $redemption->coupon_code_id,
            redemptionId: (string) $redemption->getKey(),
            orderId: $redemption->order_id === null ? null : (string) $redemption->order_id,
            brandId: (string) $redemption->brand_id,
            discountNet: (string) $redemption->discount_net,
            discountGross: (string) $redemption->discount_gross,
            currency: (string) $redemption->currency,
            releasedAt: $redemption->released_at->toIso8601String(),
            reason: (string) $redemption->released_reason,
        );
    }
}
