<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\Concerns\ChecksCartPayer;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Coupons\CartPricing;
use Konventix\Commerce\Coupons\CouponCheck;
use Konventix\Commerce\Coupons\CouponMissLimiter;
use Konventix\Commerce\Coupons\ValidateCouponCode;
use Konventix\Commerce\Enums\CouponRefusal;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use LogicException;

/**
 * Puts a code on the payer's own open cart (spec §6). Validated against the
 * cart as it is right now — its live lines, its list-price total, and the
 * codes already on it after `CartPricing` re-validated them — and stored
 * only when valid. Nothing is reserved: limits are re-counted under lock
 * at checkout (Task 5).
 *
 * The answer is the `CouponCheck` either way; the controller turns a
 * refusal into a field error. Applying a code already on the cart is
 * answered as valid and stores nothing. The cart row is locked first
 * (#233's order) so two quick applies cannot both take the next position;
 * a code is a cart write, so the hold slides like on every other.
 * A refused code counts as a miss and too many lock the payer's code entry
 * (`CouponMissLimiter`, spec §12).
 *
 * `$reapplication` (#441) is the system putting back a code the buyer had
 * already entered — "Pay now" after an expired checkout. It is the same
 * validation, but it is not the buyer typing: it neither waits behind a
 * lockout nor ever counts as a miss.
 */
final class ApplyCouponCode implements AuthorizesRows, AuthorizingAction
{
    use ChecksCartPayer;
    use LocksTheCartBeforeItsLines;

    public function __construct(
        private readonly CartPricing $cartPricing,
        private readonly ValidateCouponCode $validator,
        private readonly CouponMissLimiter $misses,
    ) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $cart = $arguments[0] ?? null;

        return $cart instanceof Cart && $this->mayActOnCartId($actor, (string) $cart->getKey());
    }

    /**
     * @throws ValidationException while the payer is locked out of code entry (spec §12)
     */
    public function handle(Cart $cart, string $code, bool $reapplication = false): CouponCheck
    {
        $payerId = (string) $cart->payer_user_id;

        if (! $reapplication && $this->misses->lockedForSeconds($payerId) > 0) {
            throw ValidationException::withMessages(['code' => $this->misses->message($payerId)]);
        }

        return DB::transaction(function () use ($cart, $code, $reapplication): CouponCheck {
            $locked = $this->lockCart((string) $cart->getKey());

            if (! $locked->isOpen()) {
                throw new LogicException('Codes are applied to an open cart only.');
            }

            $priced = $this->cartPricing->price($locked);
            $normalized = CouponCode::normalize($code);

            foreach ($priced->appliedCodes as $applied) {
                if ($applied->code === $normalized) {
                    return new CouponCheck(coupon: $applied->coupon, code: $applied, refusal: null);
                }
            }

            $check = $this->validator->check(
                (string) $locked->brand_id,
                $normalized,
                (string) $locked->payer_user_id,
                $priced->lines,
                array_map(static fn (CouponCode $applied): Coupon => $applied->coupon, $priced->appliedCodes),
                $priced->subtotalGross,
            );

            if (! $check->isValid()) {
                if (! $reapplication && $check->refusal === CouponRefusal::Unknown) {
                    $this->misses->miss((string) $locked->payer_user_id);
                }

                return $check;
            }

            $row = new CartCouponCode([
                'cart_id' => $locked->getKey(),
                'coupon_code_id' => $check->code->getKey(),
                'position' => (int) CartCouponCode::withoutBrandScope()->where('cart_id', $locked->getKey())->max('position') + 1,
            ]);
            $row->brand_id = $locked->brand_id;
            $row->save();

            $locked->touchExpiry();

            return $check;
        });
    }
}
