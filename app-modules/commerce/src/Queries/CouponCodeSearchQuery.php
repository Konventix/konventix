<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The coupon codes of the given brands across their coupons, for the console
 * search (#677). `CouponCodesQuery` lists the codes of one coupon the editor
 * found; a search has no coupon yet, so this is its cross-coupon counterpart
 * under the same capability (`commerce.manage-coupons`). It carries what the
 * code list carries of a code, minus the owner: the owner's account id stays
 * out of the row (the search shows no person behind a code).
 *
 * Arguments: `[0]` brand ULIDs (the search passes its reach), `[1]` an
 * optional event ULID, which narrows to the codes of the coupons the coupon
 * list shows for that event (the list's event filter). Each row carries
 * `coupon_name` and `uses_count` (reserved + spent, spec §5). Escapes
 * `BrandScope` (ADR-0029).
 *
 * @implements Query<CouponCode>
 */
final class CouponCodeSearchQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $eventId = is_string($arguments[1] ?? null) ? $arguments[1] : null;

        return CouponCode::withoutBrandScope()
            ->whereIn('coupon_codes.brand_id', $brandIds)
            ->when($eventId !== null, fn (Builder $query) => $query->whereIn('coupon_codes.coupon_id', CouponTarget::withoutBrandScope()
                ->where('kind', CouponTargetKind::Event)
                ->where('target_id', $eventId)
                ->select('coupon_id')))
            ->select('coupon_codes.*')
            ->addSelect([
                'coupon_name' => Coupon::withoutBrandScope()->select('name')->whereColumn('coupons.id', 'coupon_codes.coupon_id')->limit(1),
                'uses_count' => CouponRedemption::withoutBrandScope()
                    ->counting()
                    ->selectRaw('count(*)')
                    ->whereColumn('coupon_redemptions.coupon_code_id', 'coupon_codes.id'),
            ]);
    }
}
