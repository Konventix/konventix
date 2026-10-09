<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksPayer;
use Konventix\Commerce\Enums\CouponRedemptionState;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Holds validated codes for an invoice-settled registration or its waitlist
 * entry (coupons spec §6, §7 "→ reserved"), before any order exists. The
 * amounts are provisional — `PlaceOrderFromSettlementRequest` prices the
 * order and overwrites them.
 *
 * The last use goes to one buyer: the `coupons` rows are locked, then the
 * `coupon_codes` rows — always in that order (#233, as
 * `ReserveCouponRedemptions` does for the cart) — the counting redemptions
 * are re-counted, and only then is anything inserted. A limit hit under the
 * lock comes back as a refusal per code, with nothing written; the caller
 * (Registration, through `CommerceCouponQuote`) turns it into a form error.
 *
 * Dispatched with the ambient actor — the registrant submitting the form.
 */
final class ReserveRegistrationCouponRedemptions implements AuthorizesRows, AuthorizingAction
{
    use ChecksPayer;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** Only the registrant (or a system path) may hold codes in their name. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $userId = $arguments[1] ?? null;

        return is_string($userId) && $this->mayActAsPayer($actor, $userId);
    }

    /**
     * @param  list<CouponCode>  $codes  validated by `ValidateCouponCode`, in applied order
     * @param  array<string, array{net: string, gross: string}>  $amounts  provisional discount per coupon id
     * @return array<string, CouponRefusal> code => refusal; empty when every code was reserved
     */
    public function handle(
        string $brandId,
        string $userId,
        array $codes,
        array $amounts,
        string $currency,
        ?string $registrationId,
        ?string $waitlistEntryId,
    ): array {
        return DB::transaction(function () use ($brandId, $userId, $codes, $amounts, $currency, $registrationId, $waitlistEntryId): array {
            $couponIds = array_values(array_unique(array_map(fn (CouponCode $code): string => (string) $code->coupon_id, $codes)));
            $codeIds = array_map(fn (CouponCode $code): string => (string) $code->getKey(), $codes);

            $coupons = Coupon::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereIn('id', $couponIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $lockedCodes = CouponCode::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereIn('id', $codeIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $refused = [];

            foreach ($codes as $code) {
                $refusal = $this->refusalUnderLock(
                    $coupons->get($code->coupon_id),
                    $lockedCodes->get($code->getKey()),
                    $userId,
                );

                if ($refusal !== null) {
                    $refused[$code->code] = $refusal;
                }
            }

            if ($refused !== []) {
                return $refused;
            }

            foreach ($codes as $code) {
                $amount = $amounts[(string) $code->coupon_id] ?? ['net' => '0.00', 'gross' => '0.00'];

                (new CouponRedemption)->forceFill([
                    'brand_id' => $brandId,
                    'coupon_id' => $code->coupon_id,
                    'coupon_code_id' => $code->getKey(),
                    'payer_user_id' => $userId,
                    'state' => CouponRedemptionState::Reserved,
                    'order_id' => null,
                    'registration_id' => $registrationId,
                    'waitlist_entry_id' => $waitlistEntryId,
                    'discount_net' => $amount['net'],
                    'discount_gross' => $amount['gross'],
                    'currency' => $currency,
                ])->save();
            }

            return [];
        });
    }

    private function refusalUnderLock(?Coupon $coupon, ?CouponCode $code, string $userId): ?CouponRefusal
    {
        if ($coupon === null || $code === null) {
            return CouponRefusal::Unknown;
        }

        if ($code->disabled_at !== null || ! $coupon->isUsableAt(now())) {
            return CouponRefusal::Disabled;
        }

        if ($coupon->max_uses !== null && CouponRedemption::withoutBrandScope()->counting()
            ->where('coupon_id', $coupon->getKey())->count() >= $coupon->max_uses) {
            return CouponRefusal::Exhausted;
        }

        if ($code->max_uses !== null && CouponRedemption::withoutBrandScope()->counting()
            ->where('coupon_code_id', $code->getKey())->count() >= $code->max_uses) {
            return CouponRefusal::Exhausted;
        }

        if ($coupon->max_uses_per_person !== null && CouponRedemption::withoutBrandScope()->counting()
            ->where('coupon_id', $coupon->getKey())
            ->where('payer_user_id', $userId)
            ->count() >= $coupon->max_uses_per_person) {
            return CouponRefusal::PerPersonExhausted;
        }

        return null;
    }
}
