<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * One coupon for the editor and every write endpoint's finder (coupons spec
 * §9): `->find($id)` inside the console scope, else null → 404. Loads
 * targets and audiences and counts uses (reserved + spent) and codes.
 *
 * @implements Query<Coupon>
 */
final class CouponQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return Coupon::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->with(['targets' => fn ($targets) => $targets->withoutGlobalScope(BrandScope::class)->orderBy('kind')->orderBy('created_at')])
            ->with(['audiences' => fn ($audiences) => $audiences->withoutGlobalScope(BrandScope::class)->orderBy('created_at')])
            ->withCount([
                'redemptions as uses_count' => $this->counting(...),
                'codes as codes_count' => fn (Builder $codes): Builder => $codes->withoutGlobalScope(BrandScope::class),
            ])
            ->withSum(['redemptions as discount_gross_spent' => fn (Builder $redemptions): Builder => $redemptions
                ->withoutGlobalScope(BrandScope::class)
                ->where('state', CouponRedemptionState::Spent)], 'discount_gross');
    }

    /**
     * @param  Builder<CouponRedemption>  $redemptions
     * @return Builder<CouponRedemption>
     */
    private function counting(Builder $redemptions): Builder
    {
        return $redemptions->withoutGlobalScope(BrandScope::class)->counting();
    }
}
