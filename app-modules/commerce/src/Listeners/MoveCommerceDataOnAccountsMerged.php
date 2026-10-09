<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * #285 (spec B8): the payer moves. `orders.payer_user_id` is the live link
 * a person reaches their purchases through; issued invoices and credit
 * notes are immutable snapshots (ADR-0031) and are never rewritten — they
 * reach the survivor through their order.
 *
 * Carts: at most one open cart per payer and brand
 * (`carts_one_open_per_payer`). Where both accounts hold one, the closed
 * account's cart is abandoned: it stays on the closed account and becomes
 * due now, so `commerce:expire-carts` releases its lines on its next run
 * with its usual events — nothing is released inside the merge
 * transaction, and a preview's rollback has nothing to undo. Every other
 * cart (open elsewhere, expired, checked out) moves.
 *
 * Coupons (#440): redemptions follow the payer, so per-person limits count
 * the survivor's uses from both accounts. A personal code moves unless the
 * survivor already holds a code of the same coupon (one per owner and
 * coupon, `coupon_codes` unique) — that one stays on the closed account
 * and the clash is reported.
 */
final class MoveCommerceDataOnAccountsMerged
{
    private const string MODULE = 'commerce';

    public function handle(AccountsMerged $event): void
    {
        $report = app(AccountMergeReport::class);
        $from = $event->mergedUserId;
        $to = $event->survivingUserId;

        $report->record(self::MODULE, 'Orders', Order::withoutBrandScope()
            ->where('payer_user_id', $from)
            ->update(['payer_user_id' => $to]));

        $survivorOpenBrands = Cart::withoutBrandScope()
            ->where('payer_user_id', $to)
            ->where('status', CartStatus::Open->value)
            ->pluck('brand_id')
            ->all();

        $abandoned = Cart::withoutBrandScope()
            ->where('payer_user_id', $from)
            ->where('status', CartStatus::Open->value)
            ->whereIn('brand_id', $survivorOpenBrands)
            ->where('expires_at', '>', now())
            ->update(['expires_at' => now()]);

        for ($i = 0; $i < $abandoned; $i++) {
            $report->conflict(self::MODULE, 'Open cart on the same brand', "The surviving account keeps its cart; the closed account's cart is released at the next cart sweep.");
        }

        $report->record(self::MODULE, 'Carts', Cart::withoutBrandScope()
            ->where('payer_user_id', $from)
            ->where(fn ($query) => $query
                ->where('status', '!=', CartStatus::Open->value)
                ->orWhereNotIn('brand_id', $survivorOpenBrands))
            ->update(['payer_user_id' => $to]));

        $survivorCouponIds = CouponCode::withoutBrandScope()
            ->where('owner_user_id', $to)
            ->pluck('coupon_id')
            ->all();

        $clashing = CouponCode::withoutBrandScope()
            ->where('owner_user_id', $from)
            ->whereIn('coupon_id', $survivorCouponIds)
            ->count();

        for ($i = 0; $i < $clashing; $i++) {
            $report->conflict(self::MODULE, 'Personal coupon code for the same coupon', "The surviving account keeps its own code; the closed account's code stays with the closed account.");
        }

        $report->record(self::MODULE, 'Personal coupon codes', CouponCode::withoutBrandScope()
            ->where('owner_user_id', $from)
            ->whereNotIn('coupon_id', $survivorCouponIds)
            ->update(['owner_user_id' => $to]));

        $report->record(self::MODULE, 'Coupon redemptions', CouponRedemption::withoutBrandScope()
            ->where('payer_user_id', $from)
            ->update(['payer_user_id' => $to]));
    }
}
