<?php

declare(strict_types=1);

namespace Konventix\Commerce\Coupons;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Konventix\Commerce\Enums\CouponAudienceRule;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Platform\Audience\EventAttendance;
use Konventix\Platform\Audience\EventAudience;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * May this code be used here and now (spec §5)? A domain service, not an
 * Action: it writes nothing, and every caller — `ApplyCouponCode`,
 * `CartPricing`, the checkout reservation, the invoice-type preview — is
 * already an authorised Action or runs inside one. It lives outside
 * `src/Actions` because Commerce's architecture test makes every class
 * there an `AuthorizingAction` (R10).
 *
 * Brand-explicit: every query escapes `BrandScope` and filters on the
 * brand it is handed, so the answer is the same on a brand host, in a
 * queued job or inside a system-actor dispatch.
 *
 * Limits count `reserved` and `spent` redemptions (`scopeCounting()`); the
 * count is advisory here — the checkout reservation re-counts under the
 * coupon and code row locks (Task 5), which is where the last use is
 * actually decided.
 */
final class ValidateCouponCode
{
    public function __construct(private readonly CouponPricer $pricer) {}

    /**
     * @param  list<PricedLine>  $lines
     * @param  list<Coupon>  $appliedCoupons  the valid coupons already on the order, applied order
     * @param  numeric-string  $orderGrossBeforeCoupons
     */
    public function check(
        string $brandId,
        string $code,
        string $payerUserId,
        array $lines,
        array $appliedCoupons,
        string $orderGrossBeforeCoupons,
    ): CouponCheck {
        $couponCode = $this->find($brandId, $code);

        // A stranger's personal code answers exactly like no code at all:
        // no coupon, no code, the same reason (spec §5).
        if ($couponCode === null || ($couponCode->isPersonal() && $couponCode->owner_user_id !== $payerUserId)) {
            return new CouponCheck(coupon: null, code: null, refusal: CouponRefusal::Unknown);
        }

        $coupon = $couponCode->coupon;

        return new CouponCheck(
            coupon: $coupon,
            code: $couponCode,
            refusal: $this->refusalFor($coupon, $couponCode, $payerUserId, $lines, $appliedCoupons, $orderGrossBeforeCoupons),
        );
    }

    /**
     * "Available for you" (D-CPN-08): the person's personal codes that are
     * switched on, whose coupon is usable now, and that have a use left —
     * for the coupon, the code and this person. Audience and lines are not
     * judged here; applying the code does that.
     *
     * @return Collection<int, CouponCode>
     */
    public function availablePersonalCodes(string $brandId, string $userId): Collection
    {
        $now = now();

        $codes = $this->codes($brandId)
            ->where('coupon_codes.owner_user_id', $userId)
            ->whereNull('coupon_codes.disabled_at')
            ->whereIn('coupon_codes.coupon_id', $this->usableCouponIds($now))
            ->orderBy('coupon_codes.created_at')
            ->orderBy('coupon_codes.id')
            ->get();

        if ($codes->isEmpty()) {
            return $codes;
        }

        // Three grouped counts for the whole list instead of up to three per
        // code (the page lists every code a person holds). The same rule as
        // `exhausted()` / `exhaustedFor()`, applied to a batch.
        $couponIds = $codes->pluck('coupon_id')->unique()->values()->all();
        $codeIds = $codes->modelKeys();

        $byCoupon = $this->uses()->whereIn('coupon_redemptions.coupon_id', $couponIds)
            ->groupBy('coupon_redemptions.coupon_id')
            ->selectRaw('coupon_redemptions.coupon_id as group_id, count(*) as uses')
            ->pluck('uses', 'group_id');
        $byCode = $this->uses()->whereIn('coupon_redemptions.coupon_code_id', $codeIds)
            ->groupBy('coupon_redemptions.coupon_code_id')
            ->selectRaw('coupon_redemptions.coupon_code_id as group_id, count(*) as uses')
            ->pluck('uses', 'group_id');
        $byPerson = $this->uses()->whereIn('coupon_redemptions.coupon_id', $couponIds)
            ->where('coupon_redemptions.payer_user_id', $userId)
            ->groupBy('coupon_redemptions.coupon_id')
            ->selectRaw('coupon_redemptions.coupon_id as group_id, count(*) as uses')
            ->pluck('uses', 'group_id');

        return $codes
            ->filter(static function (CouponCode $code) use ($byCoupon, $byCode, $byPerson): bool {
                $coupon = $code->coupon;

                return ! ($coupon->max_uses !== null && (int) ($byCoupon[$coupon->id] ?? 0) >= $coupon->max_uses)
                    && ! ($code->max_uses !== null && (int) ($byCode[$code->getKey()] ?? 0) >= $code->max_uses)
                    && ! ($coupon->max_uses_per_person !== null && (int) ($byPerson[$coupon->id] ?? 0) >= $coupon->max_uses_per_person);
            })
            ->values();
    }

    /**
     * D-CPN-14: the code field shows only when typing a code could help —
     * a switched-on shared code of a usable coupon exists in the brand.
     */
    public function acceptsSharedCodes(string $brandId): bool
    {
        $now = now();

        return CouponCode::withoutBrandScope()
            ->where('coupon_codes.brand_id', $brandId)
            ->whereNull('coupon_codes.owner_user_id')
            ->whereNull('coupon_codes.disabled_at')
            ->whereIn('coupon_codes.coupon_id', $this->usableCouponIds($now))
            ->exists();
    }

    /**
     * The ids of the brand-agnostic coupons usable at `$now`, as a subquery.
     */
    private function usableCouponIds(CarbonInterface $now): \Illuminate\Database\Query\Builder
    {
        return Coupon::withoutBrandScope()->usableAt($now)->select('coupons.id')->toBase();
    }

    private function find(string $brandId, string $code): ?CouponCode
    {
        $normalized = CouponCode::normalize($code);

        // Invalid UTF-8 normalizes to '' (Task 1 review): unknown, never a lookup.
        if ($normalized === '') {
            return null;
        }

        return $this->codes($brandId)->where('coupon_codes.code', $normalized)->first();
    }

    /**
     * The brand's codes with what pricing and validation read, every
     * relation unscoped like the parent query.
     *
     * @return Builder<CouponCode>
     */
    private function codes(string $brandId): Builder
    {
        $unscoped = static fn ($query) => $query->withoutGlobalScope(BrandScope::class);

        return CouponCode::withoutBrandScope()
            ->where('coupon_codes.brand_id', $brandId)
            ->with(['coupon' => $unscoped, 'coupon.targets' => $unscoped, 'coupon.audiences' => $unscoped]);
    }

    /**
     * @param  list<PricedLine>  $lines
     * @param  list<Coupon>  $appliedCoupons
     * @param  numeric-string  $orderGrossBeforeCoupons
     */
    private function refusalFor(
        Coupon $coupon,
        CouponCode $code,
        string $payerUserId,
        array $lines,
        array $appliedCoupons,
        string $orderGrossBeforeCoupons,
    ): ?CouponRefusal {
        $now = now();

        if ($code->disabled_at !== null || $coupon->disabled_at !== null || $coupon->archived_at !== null) {
            return CouponRefusal::Disabled;
        }

        if ($coupon->starts_at->greaterThan($now)) {
            return CouponRefusal::NotStarted;
        }

        if ($coupon->ends_at !== null && ! $coupon->ends_at->greaterThan($now)) {
            return CouponRefusal::Expired;
        }

        if ($this->exhausted($coupon, $code)) {
            return CouponRefusal::Exhausted;
        }

        if ($this->exhaustedFor($coupon, $payerUserId)) {
            return CouponRefusal::PerPersonExhausted;
        }

        if (! $this->admits($coupon, $payerUserId)) {
            return CouponRefusal::Audience;
        }

        if (! $this->appliesToAnyLine($coupon, $lines)) {
            return CouponRefusal::NoEligibleLine;
        }

        // Rule 7: against the order total before any coupon.
        if ($coupon->min_order_gross !== null && bccomp($orderGrossBeforeCoupons, $coupon->min_order_gross, 2) < 0) {
            return CouponRefusal::MinOrder;
        }

        if (! $this->combinesWith($coupon, $appliedCoupons)) {
            return CouponRefusal::NotCombinable;
        }

        return null;
    }

    private function exhausted(Coupon $coupon, CouponCode $code): bool
    {
        if ($coupon->max_uses !== null && $this->uses()->where('coupon_redemptions.coupon_id', $coupon->id)->count() >= $coupon->max_uses) {
            return true;
        }

        return $code->max_uses !== null
            && $this->uses()->where('coupon_redemptions.coupon_code_id', $code->id)->count() >= $code->max_uses;
    }

    private function exhaustedFor(Coupon $coupon, string $payerUserId): bool
    {
        return $coupon->max_uses_per_person !== null
            && $this->uses()
                ->where('coupon_redemptions.coupon_id', $coupon->id)
                ->where('coupon_redemptions.payer_user_id', $payerUserId)
                ->count() >= $coupon->max_uses_per_person;
    }

    /**
     * @return Builder<CouponRedemption>
     */
    private function uses(): Builder
    {
        return CouponRedemption::withoutBrandScope()->counting();
    }

    /**
     * D-CPN-06: no rows admit everyone; several rows mean any of them.
     * Both Platform contracts are resolved at call time — `EventAudience`
     * is bound `scoped()` (.ai/rules/listeners.md), and `EventAttendance`
     * may be unbound, which fails closed.
     */
    private function admits(Coupon $coupon, string $payerUserId): bool
    {
        if ($coupon->audiences->isEmpty()) {
            return true;
        }

        return $coupon->audiences->contains(static fn (CouponAudience $audience): bool => match ($audience->rule) {
            CouponAudienceRule::EventAudience => app(EventAudience::class)->includes($payerUserId, $audience->event_id),
            CouponAudienceRule::EventAttended => app()->bound(EventAttendance::class)
                && app(EventAttendance::class)->attended($payerUserId, $audience->event_id),
        });
    }

    /**
     * @param  list<PricedLine>  $lines
     */
    private function appliesToAnyLine(Coupon $coupon, array $lines): bool
    {
        foreach ($lines as $line) {
            if ($line->quantity > 0 && $this->pricer->matches($coupon, $line->subject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * D-CPN-04: a non-combinable coupon stands alone — it joins nothing and
     * nothing joins it. One coupon discounts an order once, whichever of
     * its codes is typed second.
     *
     * @param  list<Coupon>  $appliedCoupons
     */
    private function combinesWith(Coupon $coupon, array $appliedCoupons): bool
    {
        if ($appliedCoupons === []) {
            return true;
        }

        if (! $coupon->combinable) {
            return false;
        }

        foreach ($appliedCoupons as $applied) {
            if ($applied->id === $coupon->id || ! $applied->combinable) {
                return false;
            }
        }

        return true;
    }
}
