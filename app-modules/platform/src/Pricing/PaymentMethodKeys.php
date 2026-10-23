<?php

declare(strict_types=1);

namespace Konventix\Platform\Pricing;

/**
 * The words a ticket type uses to name a payment method (ADR-0091 point 1,
 * D-REG-32): the providers a brand may connect, plus `invoice`.
 *
 * Here rather than in Commerce because two modules speak them and neither
 * may import the other (ADR-0004): Registration validates a type's list
 * against `ALL`, and Commerce, which owns the accounts, reads the same keys
 * back off a cart line. `ACCOUNTS` is Commerce's
 * `Settlement\SettlementProviders::CONNECTABLE`, in its order;
 * `PaymentMethodCatalogueBindingTest` in Commerce pins the two equal, so a
 * provider added there fails until it is added here.
 *
 * `manual` and `none` are never listed: the first is a person's console
 * booking, the second a zero-total order, and neither is a payer's choice
 * (ADR-0081 point 3). `invoice` is not an account either — it is a route of
 * the order (ADR-0081 point 1) — and an empty list never includes it
 * (ADR-0091 point 1).
 */
final class PaymentMethodKeys
{
    public const string INVOICE = 'invoice';

    /**
     * The connectable providers, in the order the settlement console offers
     * them.
     *
     * @var list<string>
     */
    public const array ACCOUNTS = ['stripe', 'mollie', 'unzer', 'bank_transfer', 'on_site'];

    /**
     * Every key a type may list, in the order every list is kept in:
     * the accounts in `ACCOUNTS` order, invoice last (design §10, Q6).
     *
     * @var list<string>
     */
    public const array ALL = [...self::ACCOUNTS, self::INVOICE];

    /**
     * The given keys, deduplicated and put in `ALL` order. A key outside
     * the vocabulary is dropped: callers validate first, so this never
     * hides a mistake that reached it from a form.
     *
     * @param  array<int, string>  $keys
     * @return list<string>
     */
    public static function ordered(array $keys): array
    {
        return array_values(array_intersect(self::ALL, $keys));
    }
}
