<?php

declare(strict_types=1);

namespace Konventix\Commerce\Enums;

/**
 * An order's settlement state (SPEC.md "Owns" — `Order` — "the authoritative
 * record of what was ordered ... in which currency", ADR-0006). Commerce
 * stays dormant for `settlement: free` registrations (ADR-0026): no
 * `Order` row is ever created for one, so this catalogue only describes
 * orders that exist because something needs to be paid.
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Cancelled = 'cancelled';

    /**
     * Money went back to the payer (ADR-0037). Distinct from `Cancelled`,
     * which says the order was called off — an order can be cancelled without
     * ever having been paid, and a refunded one was definitely paid first.
     */
    case Refunded = 'refunded';

    /**
     * The order was paid and the money was taken back (ADR-0057 point 3):
     * the sale stands and the amount is owed again. Deliberately not back
     * to `Pending` — `Pending` is what the checkout-grace sweep cancels
     * after sixty minutes (`ExpireCarts`) and what "never paid" means on
     * every screen. `RecordPaymentSuccess` settles an order in this state
     * exactly as it settles a pending one, so the money can come back by
     * the pay link, the door POS or a bank transfer.
     */
    case PaymentReversed = 'payment_reversed';

    /**
     * "Checkout abandoned" (D-CHK-01, ADR-0094, #649): the order never was
     * more than a payer on a payment page — no money, no document, no
     * booking, and every hosted attempt ended without a real failure
     * (`Orders\AbandonedCheckouts` is the rule). Set by the checkout-grace
     * sweep (`ExpireCarts`) instead of `Cancelled`, and by
     * `commerce:reclassify-abandoned-orders` for the rows written before.
     *
     * A terminal state exactly like `Cancelled` for everything that asks
     * "is this order over, unpaid?" — `isCalledOff()` answers both — but its
     * own word on every screen: lists hide it by default (D-CHK-05), the
     * metrics count it apart, and `commerce:purge-abandoned-checkouts`
     * deletes it after thirty days (D-CHK-06). Money that arrives for it
     * anyway is unapplied money, as for a cancelled order (ADR-0057 point 9).
     */
    case Abandoned = 'abandoned';

    /**
     * Whether the order was called off before it was paid — cancelled, or
     * abandoned at checkout (D-CHK-01). The question every "can money still
     * be applied here?" guard asks; a refunded order was paid first and is
     * deliberately not part of it.
     */
    public function isCalledOff(): bool
    {
        return $this === self::Cancelled || $this === self::Abandoned;
    }

    /**
     * `isCalledOff()` as the stored values, for a query.
     *
     * @return list<string>
     */
    public static function calledOffValues(): array
    {
        return [self::Cancelled->value, self::Abandoned->value];
    }
}
