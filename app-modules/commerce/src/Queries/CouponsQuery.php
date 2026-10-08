<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * The coupon index (coupons spec §9), brand-narrowed to the console scope
 * and shared with the Token API (Task 14): `[brandIds, ?status, ?eventId]`.
 * Without a status every coupon that is not archived is listed. Uses count
 * reserved and spent redemptions (spec §5); the discount total sums spent
 * ones. The admin host hardens `BrandScope` to zero rows (ADR-0029), so
 * every relation subquery escapes it.
 *
 * @implements Query<Coupon>
 */
final class CouponsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageCoupons;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $status = is_string($arguments[1] ?? null) ? $arguments[1] : null;
        $eventId = is_string($arguments[2] ?? null) ? $arguments[2] : null;
        $now = now();

        $query = Coupon::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->withCount(['redemptions as uses_count' => $this->counting(...)])
            ->withSum(['redemptions as discount_gross_spent' => fn (Builder $redemptions): Builder => $redemptions
                ->withoutGlobalScope(BrandScope::class)
                ->where('state', CouponRedemptionState::Spent)], 'discount_gross')
            ->with(['targets' => fn ($targets) => $targets->withoutGlobalScope(BrandScope::class)])
            ->with(['audiences' => fn ($audiences) => $audiences->withoutGlobalScope(BrandScope::class)]);

        match ($status) {
            CouponStatus::Archived->value => $query->whereNotNull('archived_at'),
            CouponStatus::SwitchedOff->value => $query->whereNull('archived_at')->whereNotNull('disabled_at'),
            CouponStatus::Scheduled->value => $query->whereNull('archived_at')->whereNull('disabled_at')->where('starts_at', '>', $now),
            CouponStatus::Expired->value => $query->whereNull('archived_at')->whereNull('disabled_at')
                ->where('starts_at', '<=', $now)->whereNotNull('ends_at')->where('ends_at', '<=', $now),
            CouponStatus::Active->value => $query->whereNull('archived_at')->whereNull('disabled_at')
                ->where('starts_at', '<=', $now)
                ->where(fn (Builder $inner): Builder => $inner->whereNull('ends_at')->orWhere('ends_at', '>', $now)),
            default => $query->whereNull('archived_at'),
        };

        if ($eventId !== null) {
            $query->whereIn('id', CouponTarget::withoutBrandScope()
                ->where('kind', CouponTargetKind::Event)
                ->where('target_id', $eventId)
                ->select('coupon_id'));
        }

        return $query;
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
