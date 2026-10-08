<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\CouponRedeemed;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * `reserved → spent` (spec §7): the order the uses were reserved on is paid —
 * by a provider, a booking, or a €0 order settling itself. Only reserved rows
 * move, so a replayed `OrderPaid` and a repayment after a reversal spend
 * nothing twice. System only: dispatched by `SpendCouponRedemptionsOnOrderPaid`
 * as `commerce:coupons`.
 *
 * Runs inside `RecordPaymentSuccess`'s transaction, which holds the order and
 * payment locks; it locks only the order's own redemption rows, which no
 * reservation locks (`ReserveCouponRedemptions` locks coupons and codes, then
 * inserts), so the two never wait on each other in opposite directions.
 */
final class SpendCouponRedemptions implements AuthorizesRows, AuthorizingAction
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $actor->type === ActorType::System;
    }

    public function handle(Order $order): int
    {
        $events = [];

        $count = DB::transaction(function () use ($order, &$events): int {
            $reserved = CouponRedemption::withoutBrandScope()
                ->where('brand_id', $order->brand_id)
                ->where('order_id', $order->getKey())
                ->where('state', CouponRedemptionState::Reserved)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($reserved as $redemption) {
                $redemption->forceFill([
                    'state' => CouponRedemptionState::Spent,
                    'spent_at' => now(),
                ])->save();

                $events[] = new CouponRedeemed(
                    couponId: (string) $redemption->coupon_id,
                    couponCodeId: (string) $redemption->coupon_code_id,
                    redemptionId: (string) $redemption->getKey(),
                    orderId: (string) $order->getKey(),
                    brandId: (string) $order->brand_id,
                    discountNet: (string) $redemption->discount_net,
                    discountGross: (string) $redemption->discount_gross,
                    currency: (string) $redemption->currency,
                    redeemedAt: $redemption->spent_at->toIso8601String(),
                );
            }

            return $reserved->count();
        });

        ReleaseCouponRedemptions::dispatchAfterCommit($events);

        return $count;
    }
}
