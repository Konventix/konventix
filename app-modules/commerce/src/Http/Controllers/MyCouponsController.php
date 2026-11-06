<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Coupons\ValidateCouponCode;
use Konventix\Commerce\Data\MyCouponData;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Queries\MyCouponCodesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Targets\TargetDirectory;

/**
 * My account → Coupons (#440, coupons spec §6, D-CPN-08): the personal codes
 * this account holds on this brand — usable first, then upcoming, used and
 * expired, soonest end first within each. Reached from the account menu.
 *
 * Authorization is ownership, and it is the Query's (`MyCouponCodesQuery`):
 * only codes whose owner is the reader. Whether a code is usable is
 * `ValidateCouponCode`'s answer for the same person — this page never
 * re-derives limits, so it cannot call a code usable that the cart refuses.
 */
final class MyCouponsController
{
    private const array STATUS_ORDER = ['usable' => 0, 'upcoming' => 1, 'used' => 2, 'expired' => 3, 'switched_off' => 4];

    public function __construct(
        private readonly ValidateCouponCode $validate,
        private readonly TargetDirectory $targets,
        private readonly OperatorSettings $operatorSettings,
    ) {}

    public function index(Request $request, ActionDispatcher $dispatcher, BrandContext $brandContext): Response
    {
        $brandId = (string) $brandContext->id();
        $currency = $this->operatorSettings->currencyForBrand($brandId);

        $codes = $dispatcher->query(MyCouponCodesQuery::class)
            ->with('coupon.targets')
            ->withCount(['redemptions as uses' => static function (Builder $query): void {
                /** @var Builder<CouponRedemption> $query */
                $query->counting();
            }])
            ->get();

        $usable = $this->validate
            ->availablePersonalCodes($brandId, (string) $request->user()?->getKey())
            // map-ok: the ids of the codes usable now, compared below; not a response.
            ->map(static fn (CouponCode $code): string => (string) $code->getKey())
            ->all();

        $now = now();

        $coupons = $codes
            // map-ok: builds the MyCouponData objects sorted below; no array is shaped here.
            ->map(fn (CouponCode $code): MyCouponData => MyCouponData::ofCode(
                $code,
                in_array((string) $code->getKey(), $usable, true),
                $this->appliesTo($code),
                $now,
                $currency,
            ))
            ->sortBy(static fn (MyCouponData $coupon): array => [
                self::STATUS_ORDER[$coupon->status],
                $coupon->validUntil === null ? PHP_INT_MAX : strtotime($coupon->validUntil),
            ])
            ->values()
            ->all();

        return Inertia::render('commerce/my/Coupons', ['coupons' => MyCouponData::collect($coupons)]);
    }

    /**
     * @return list<string>
     */
    private function appliesTo(CouponCode $code): array
    {
        $labels = [];

        foreach ($code->coupon->targets as $target) {
            /** @var CouponTarget $target */
            $label = $this->targets->labelFor($target->kind->value, (string) $target->target_id);

            if ($label !== null) {
                $labels[] = $label;
            }
        }

        return $labels;
    }
}
