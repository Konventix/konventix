<?php

declare(strict_types=1);

namespace Konventix\Platform\Pricing;

/**
 * Coupons for a sale that never passes through the cart (ADR-0079, coupons
 * spec §6): an `invoice`-settled registration type is invoiced at placement,
 * so its codes are entered on the registration form, reserved when the form
 * is submitted and priced when Commerce places the order.
 *
 * `EndPriceCalculator`'s inversion, one step further: Platform owns the
 * contract, Commerce binds the one implementation, and Registration crosses
 * the boundary with scalars — a line is what the type declares (net amount,
 * tax *class*, display), never a rate and never a Commerce class (ADR-0004).
 *
 * `quote()` writes nothing (the form's preview). `reserve()` holds the codes
 * against a registration or a waitlist entry, inside the caller's
 * transaction: a refusal comes back as `ok: false` and the caller turns it
 * into a form error, which rolls back everything it created. The amount in
 * a reservation is provisional; the order is priced at placement.
 */
interface CouponQuote
{
    /**
     * @param  list<string>  $codes  as typed; the implementation normalises them
     * @param  list<array{event_id: string, registration_type_id: string, quantity: int, unit_amount_net: numeric-string, tax_class: string, display: string}>  $lines
     */
    public function quote(string $brandId, string $userId, array $codes, array $lines): CouponQuoteResult;

    /**
     * Exactly one of `$registrationId` and `$waitlistEntryId` is set.
     *
     * @param  list<string>  $codes
     * @param  list<array{event_id: string, registration_type_id: string, quantity: int, unit_amount_net: numeric-string, tax_class: string, display: string}>  $lines
     */
    public function reserve(
        string $brandId,
        string $userId,
        array $codes,
        array $lines,
        ?string $registrationId,
        ?string $waitlistEntryId,
    ): CouponQuoteResult;
}
