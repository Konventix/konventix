<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * Thrown by `PlaceOrderFromCart`'s own guards — cart not open, cart empty,
 * chosen account not offered or not hosted-checkout-capable (ADR-0047
 * point 4) — never by the PSP adapter call the same Action makes once the
 * guards pass.
 *
 * The distinction is what `CartController::checkout()` catches: this
 * class only, translated to a 409 with the message below. An adapter
 * failure (a real Stripe/Mollie/Unzer error) is deliberately left
 * uncaught, the same way `CheckoutController::start()` never wraps
 * `$adapter->startCheckout()` — a raw PSP message must never reach the
 * payer disguised as a domain refusal.
 */
final class CartCheckoutRefusedException extends RuntimeException
{
    public static function cartNotOpen(string $cartId): self
    {
        return new self("Cart [{$cartId}] is not open and has no pending order to resume.");
    }

    public static function cartEmpty(string $cartId): self
    {
        return new self("Cart [{$cartId}] is empty.");
    }

    public static function accountNotOffered(string $accountId, string $brandId): self
    {
        return new self("Settlement account [{$accountId}] is not offered for brand [{$brandId}].");
    }

    /**
     * The placed (or reused) order stopped being owed between its placement
     * and the provider call — `StartDeferredSettlement` refused it under its
     * lock (final review M3, #357).
     */
    public static function orderNoLongerAwaitingPayment(): self
    {
        return new self('This order is no longer awaiting payment.');
    }

    public static function noOnlinePayment(): self
    {
        return new self('This brand takes no online payment.');
    }

    /**
     * ADR-0080 point 3: "as instructed" is only for a brand that offers no
     * selectable account; once one exists the payer chooses it.
     */
    public static function manualCheckoutNotOffered(string $brandId): self
    {
        return new self("Brand [{$brandId}] offers a payment account; its carts cannot check out as instructed.");
    }
}
