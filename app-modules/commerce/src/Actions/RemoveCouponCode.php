<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksCartPayer;
use Konventix\Commerce\Actions\Concerns\LocksTheCartBeforeItsLines;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartCouponCode;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Takes a code off a cart: the payer's ✕ on the cart page, or
 * `CartPricing` as `commerce:coupons` when a code stopped applying.
 * Idempotent — a code that is not on this cart deletes nothing, which is
 * also why another person's code id posted here changes nothing: the cart
 * is the payer's own, resolved by `MyCartQuery` before this runs.
 */
final class RemoveCouponCode implements AuthorizesRows, AuthorizingAction
{
    use ChecksCartPayer;
    use LocksTheCartBeforeItsLines;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $cart = $arguments[0] ?? null;

        return $cart instanceof Cart && $this->mayActOnCartId($actor, (string) $cart->getKey());
    }

    public function handle(Cart $cart, string $couponCodeId): void
    {
        DB::transaction(function () use ($cart, $couponCodeId): void {
            $this->lockCart((string) $cart->getKey());

            CartCouponCode::withoutBrandScope()
                ->where('cart_id', $cart->getKey())
                ->where('coupon_code_id', $couponCodeId)
                ->delete();
        });
    }
}
