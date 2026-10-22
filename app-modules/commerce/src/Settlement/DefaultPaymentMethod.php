<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Illuminate\Support\Collection as SupportCollection;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * The payment method step one of the checkout ticks in advance (ADR-0091
 * point 3, D-COM-37, design §4): the answer to "which of the offered methods
 * does this purchase start on?".
 *
 * **It answers over an offer it is handed.** What is offered — the brand's
 * accounts, narrowed by the lines and by D-COM-35 — is
 * `OfferedSettlementAccounts`' to compute (#618 changes it); this class never
 * widens it, never offers anything itself and never reaches for a method that
 * is not in the list it was given. Three rules, in this order:
 *
 *  1. **A type default the lines agree on**, among the methods on offer —
 *     which are already the ones every line allows. A line without a default
 *     of its own (a product, a type that left it to the brand) is neutral, so
 *     a ticket that wants a transfer and a T-shirt that wants nothing in
 *     particular tick the transfer (operator, 2026-10-23, amending D-COM-38's
 *     "if every item shares it"). When lines name different offered
 *     defaults, the one most lines name wins; a tie goes to the brand's
 *     default when it is among the tied, else to offer order. A default
 *     that is not offered is no opinion. A single-line cart is this rule or
 *     the next one.
 *  2. **The brand's default** (`commerce_brand_settings.default_payment_method`),
 *     when it is offered. Disconnecting the account leaves the setting in
 *     place and it simply stops matching.
 *  3. **The first offered**, in `PaymentMethodKeys::ALL` order — the connectable
 *     providers as the settlement console lists them, invoice last (design
 *     §10, Q6) — never in the order the accounts happened to be connected in.
 *     `orderedAccounts()` puts the choice list in that order too, so the
 *     method ticked in this case is the first one the payer reads.
 *
 * A key outside the vocabulary (the `null` provider of a demo brand, see
 * `LocalHostedCheckoutAdapter`) is a method like any other and sorts after
 * the known ones.
 *
 * Stateless, so a plain container resolution is safe under Octane.
 */
final class DefaultPaymentMethod
{
    public function __construct(private readonly OfferedSettlementAccounts $offered) {}

    /**
     * @param  list<string>  $offered  the keys on offer, in any order
     * @param  list<string|null>  $lineDefaults  one entry per live line: the type's default, null where it has none
     */
    public function resolve(array $offered, array $lineDefaults, ?string $brandDefault): ?string
    {
        if ($offered === []) {
            return null;
        }

        $agreed = $this->agreedLineDefault($lineDefaults, $offered, $brandDefault);

        if ($agreed !== null) {
            return $agreed;
        }

        if ($brandDefault !== null && in_array($brandDefault, $offered, true)) {
            return $brandDefault;
        }

        return self::inOfferOrder($offered)[0];
    }

    /**
     * The account whose radio is checked for these lines, out of the
     * accounts on offer — the only seam between this rule and the shape of
     * the offer. Null when nothing is offered.
     *
     * @param  iterable<CartLine|OrderLine>  $lines  the live lines of the cart, or the lines of the order
     * @param  SupportCollection<int, SettlementAccount>  $accounts  the offer, as `OfferedSettlementAccounts` computed it
     */
    public function accountFor(string $brandId, iterable $lines, SupportCollection $accounts): ?SettlementAccount
    {
        $choice = $this->choiceFor($brandId, $lines, $accounts, invoiceOffered: false);

        return $choice === null ? null : $accounts->firstWhere('id', $choice);
    }

    /**
     * The method key whose radio is checked (#619): an offered account's id,
     * or `invoice` when the offer holds it beside the accounts
     * (`OfferedSettlementAccounts::offersInvoiceForCart()`/`…ForOrder()`). A
     * type default of `invoice` wins only then; invoice sorts last, so it is
     * the first offered only when it is all there is. Null when nothing is
     * offered.
     *
     * @param  iterable<CartLine|OrderLine>  $lines  the live lines of the cart, or the lines of the order
     * @param  SupportCollection<int, SettlementAccount>  $accounts  the account offer, as `OfferedSettlementAccounts` computed it
     */
    public function choiceFor(string $brandId, iterable $lines, SupportCollection $accounts, bool $invoiceOffered): ?string
    {
        if ($accounts->isEmpty() && ! $invoiceOffered) {
            return null;
        }

        $lineDefaults = [];

        foreach ($lines as $line) {
            $lineDefaults[] = $line->default_payment_method;
        }

        // The keys the offer answers to: an account's provider, and for the
        // `null` stand-in of a demo brand every hosted provider's key as well
        // (`OfferedSettlementAccounts::methodKeysOf()`, the same reading the
        // lines' lists get). A real account of a provider keeps its key.
        $byKey = [];

        foreach ($accounts as $account) {
            $byKey[$account->provider] = $account;
        }

        foreach ($accounts as $account) {
            foreach ($this->offered->methodKeysOf($account) as $methodKey) {
                $byKey[$methodKey] ??= $account;
            }
        }

        $keys = array_map('strval', array_keys($byKey));

        if ($invoiceOffered) {
            $keys[] = InvoiceRoute::KEY;
        }

        $key = $this->resolve(
            $keys,
            $lineDefaults,
            CommerceBrandSettings::forBrand($brandId)->default_payment_method,
        );

        if ($key === null) {
            return null;
        }

        return $key === InvoiceRoute::KEY ? InvoiceRoute::KEY : (string) $byKey[$key]->getKey();
    }

    /**
     * The offer in the order the choice list shows it: `PaymentMethodKeys::ALL`
     * order, a key outside it after the known ones, ties in the order given.
     *
     * @param  SupportCollection<int, SettlementAccount>  $accounts
     * @return SupportCollection<int, SettlementAccount>
     */
    public function orderedAccounts(SupportCollection $accounts): SupportCollection
    {
        return $accounts
            ->sortBy(static fn (SettlementAccount $account): int => self::rank($account->provider))
            ->values();
    }

    /**
     * The offered default most lines name, lines without one left out; null
     * when no line names an offered method. A tie goes to the brand's default
     * when it is one of the tied, else to the earlier method in offer order,
     * so the answer never depends on the order of the lines.
     *
     * @param  list<string|null>  $lineDefaults
     * @param  list<string>  $offered
     */
    private function agreedLineDefault(array $lineDefaults, array $offered, ?string $brandDefault): ?string
    {
        $votes = array_count_values(array_values(array_filter(
            $lineDefaults,
            static fn (?string $default): bool => $default !== null && in_array($default, $offered, true),
        )));

        if ($votes === []) {
            return null;
        }

        $most = max($votes);
        $tied = array_keys(array_filter($votes, static fn (int $count): bool => $count === $most));

        if ($brandDefault !== null && in_array($brandDefault, $tied, true)) {
            return $brandDefault;
        }

        return self::inOfferOrder(array_map(strval(...), $tied))[0];
    }

    /**
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function inOfferOrder(array $keys): array
    {
        usort($keys, static fn (string $a, string $b): int => self::rank($a) <=> self::rank($b));

        return $keys;
    }

    private static function rank(string $key): int
    {
        $position = array_search($key, PaymentMethodKeys::ALL, true);

        return $position === false ? count(PaymentMethodKeys::ALL) : $position;
    }
}
