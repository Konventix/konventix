<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\GiveCouponUseBack;
use Konventix\Commerce\Data\CouponRedemptionRowData;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Queries\CouponQuery;
use Konventix\Commerce\Queries\CouponRedemptionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;

/**
 * A coupon's uses (coupons spec §9 "Redemptions tab", §7): order, person,
 * amount, state, and "Give use back" for a spent use or an order-less reserved one — Task 6's
 * `GiveCouponUseBack`, audited there; the row stays.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class CouponRedemptionAdminController
{
    public function index(string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory): Response
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);

        $redemptions = $dispatcher->query(CouponRedemptionsQuery::class, $model)->paginate(50);

        $payers = $directory->namesFor(
            // map-ok: the payer ids handed to the user directory, not a response.
            array_values(array_unique(array_map(fn (CouponRedemption $row): string => (string) $row->payer_user_id, $redemptions->items()))),
            [(string) $model->brand_id],
        );

        return Inertia::render('admin/coupons/Redemptions', [
            'coupon' => [
                'id' => (string) $model->getKey(),
                'name' => $model->name,
                'brandName' => $scope->brandNames()[$model->brand_id] ?? '—',
                'status' => CouponStatus::of($model, now())->value,
            ],
            'redemptions' => $redemptions->through(fn (CouponRedemption $row): array => (new CouponRedemptionRowData(
                id: (string) $row->getKey(),
                code: (string) $row->getAttribute('code'),
                payerName: $payers[(string) $row->payer_user_id]['name'] ?? null,
                payerUsername: $payers[(string) $row->payer_user_id]['username'] ?? null,
                orderId: $row->order_id === null ? null : (string) $row->order_id,
                orderUrl: $row->order_id === null ? null : route('admin.orders.show', $row->order_id, false),
                discountGross: (string) $row->discount_gross,
                currency: (string) $row->currency,
                state: $row->state->value,
                releasedReason: $row->released_reason,
                createdAt: $row->created_at->toIso8601String(),
                canGiveBack: GiveCouponUseBack::mayBeGivenBack($row),
            ))->toArray()),
        ]);
    }

    public function giveBack(Request $request, string $coupon, string $redemption, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        /** @var CouponRedemption|null $row */
        $row = $dispatcher->query(CouponRedemptionsQuery::class, $model)->find($redemption);
        abort_if($row === null, 404);

        $dispatcher->dispatch(GiveCouponUseBack::class, $row, (string) $validated['reason']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The use was given back.')]);

        return back();
    }

    private function findCoupon(ActionDispatcher $dispatcher, ConsoleScope $scope, string $coupon): Coupon
    {
        /** @var Coupon|null $model */
        $model = $dispatcher->query(CouponQuery::class, $scope->brandIds())->find($coupon);

        abort_if($model === null, 404);

        return $model;
    }
}
