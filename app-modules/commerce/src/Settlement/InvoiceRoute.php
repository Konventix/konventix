<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * The invoice chosen at checkout (ADR-0091 point 2, D-COM-36, #619): one of
 * the methods step one may offer, and the one that is no account. An order
 * paid this way records its route as its invoice (ADR-0081 point 1) — the
 * Rechnung with payment terms issued at placement — and writes no payment
 * row; the money comes in later and a person books it, or the payer pays the
 * invoice online, while the dunning ladder chases it (ADR-0071 as amended).
 *
 * Passed where an account would be — `PlaceOrderFromCart`, `StartOrderPayment`
 * — so "one route per order" stays one argument. A method key on the
 * checkout (`ChoosesSettlementAccount`) is an account id or `KEY`.
 *
 * Three rules every caller shares live here:
 *
 * - **the billing address** (design §6): choosing invoice requires a complete
 *   postal address whatever the total — `guardBillingParty()`, the
 *   `PlaceOrderFromCart::guardBillingAddress()` refusal shape, keyed to the
 *   field;
 * - **the terms** (design §10, Q3): the shortest `terms_days` the lines
 *   carry, copied from the ticket type with the settlement request (#616);
 *   `DEFAULT_TERMS_DAYS` only when no line names any, which Registration
 *   never sends;
 * - **the label** on the choice list, naming those terms.
 *
 * Stateless; an instance carries nothing, so `new InvoiceRoute` anywhere is
 * the same route.
 */
final readonly class InvoiceRoute
{
    /** The method key of the choice list, and the provider the events carry. */
    public const string KEY = PaymentMethodKeys::INVOICE;

    /** Registration's own column default for `registration_types.terms_days`. */
    public const int DEFAULT_TERMS_DAYS = 14;

    /**
     * The field names the address arrives under on the cart and the pay page.
     *
     * @var array<string, string> field => what `BillingPartyData` calls it
     */
    private const array ADDRESS_FIELDS = [
        'billingAddressLine' => 'addressLine',
        'billingPostalCode' => 'postalCode',
        'billingCity' => 'city',
        'billingCountryCode' => 'countryCode',
    ];

    public function provider(): string
    {
        return self::KEY;
    }

    /**
     * Refuses a party without a complete postal address — street, postal
     * code, city, country (`BillingPartyData::hasPostalAddress()`) — with one
     * message per missing field, the way a form error is shown.
     *
     * @throws ValidationException
     */
    public static function guardBillingParty(?BillingPartyData $party): void
    {
        if ($party !== null && $party->hasPostalAddress()) {
            return;
        }

        $missing = array_keys(array_filter(
            self::ADDRESS_FIELDS,
            static fn (string $property): bool => $party?->{$property} === null,
        ));

        throw ValidationException::withMessages(array_fill_keys(
            $missing,
            __('Paying by invoice needs your full billing address.'),
        ));
    }

    /**
     * The payment terms of an invoice for these lines: the shortest any line
     * carries (Q3), else the default.
     *
     * @param  iterable<CartLine|OrderLine>  $lines
     */
    public static function termsDaysOf(iterable $lines): int
    {
        $shortest = null;

        foreach ($lines as $line) {
            if ($line->terms_days !== null && ($shortest === null || $line->terms_days < $shortest)) {
                $shortest = $line->terms_days;
            }
        }

        return $shortest ?? self::DEFAULT_TERMS_DAYS;
    }

    /**
     * What the choice list calls the method: the word, and the terms the
     * Rechnung will carry.
     */
    public static function label(int $termsDays): string
    {
        return __('Invoice (payable within :days days)', ['days' => (string) $termsDays]);
    }
}
