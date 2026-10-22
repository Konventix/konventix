<?php

declare(strict_types=1);

namespace Konventix\Commerce\Exceptions;

use RuntimeException;

/**
 * Thrown by `PlaceOrderFromCart`'s own guards — cart not open, cart empty,
 * chosen account not offered or not hosted-checkout-capable (ADR-0047
 * point 4), lines that share no payment method (D-COM-38), an invoice the
 * lines do not allow (#619) — never by the PSP adapter call the same Action
 * makes once the guards pass.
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
     * #619: invoice was chosen for a cart some line of which does not list
     * it (a product, a type without invoice) — the route is not offered.
     */
    public static function invoiceNotOffered(string $brandId): self
    {
        return new self("Invoice is not offered for this cart of brand [{$brandId}].");
    }

    /**
     * The placed (or reused) order stopped being owed between its placement
     * and the provider call — `StartDeferredSettlement` (or, for the
     * invoice, `StartInvoiceSettlement`) refused it under its lock (final
     * review M3, #357).
     */
    public static function orderNoLongerAwaitingPayment(): self
    {
        return new self('This order is no longer awaiting payment.');
    }

    /**
     * D-COM-38: the cart's lines share no payment method. `$hint` is the
     * sentence that names the items (`PaymentMethodConflict`), which is what
     * the payer reads; one order per checkout stays (ADR-0047 point 4).
     */
    public static function noSharedPaymentMethod(string $hint): self
    {
        return new self($hint);
    }

    public static function noOnlinePayment(): self
    {
        return new self('This brand takes no online payment.');
    }

    /**
     * A cart that still costs money reached checkout without an account —
     * the "no payment needed" route is for a €0 cart only (spec §8).
     */
    public static function paymentNeeded(): self
    {
        return new self('This order still needs a payment option.');
    }
}
