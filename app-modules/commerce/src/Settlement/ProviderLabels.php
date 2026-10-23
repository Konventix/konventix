<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * The human-readable settlement label a paid invoice and its mail print
 * (ADR-0048) — `OrderPaid::settlementMethod` is the provider's own scalar
 * key (`Payment::provider`), never something to show a payer verbatim.
 *
 * `'null'` — `SettlementAccount::PROVIDER_NULL`, the key
 * `LocalHostedCheckoutAdapter::startCheckout()` actually stamps on a
 * `Payment` in `local`/`testing` (a demo brand with no PSP connected, see
 * that class's own docblock) — is a real, exercised case here, not a
 * hypothetical: every dev/demo payment goes through it.
 *
 * Translated in the locale of whoever asks (ADR-0068). Where the label is
 * snapshotted — `invoices.paid_via` — it is frozen in the locale the invoice
 * was issued in, like the rest of the document.
 */
final class ProviderLabels
{
    /**
     * The providers a person settles by hand (ADR-0071): the console's
     * awaiting-settlement filter offers exactly these.
     *
     * @return list<string>
     */
    public static function deferredProviders(): array
    {
        return SettlementAccount::DEFERRED_PROVIDERS;
    }

    /**
     * The provider label, followed by the booked method where there is one
     * (#359): "Bank transfer / manual – Cash".
     */
    public static function labelWithMethod(string $provider, ?string $method): string
    {
        $label = self::labelFor($provider);
        $booked = $method === null ? null : PaymentMethod::tryFrom($method);

        return $booked === null ? $label : $label.' – '.$booked->label();
    }

    public static function labelFor(string $provider): string
    {
        return match ($provider) {
            'stripe' => 'Stripe',
            'mollie' => 'Mollie',
            'unzer' => 'Unzer',
            'bank_transfer' => __('Bank transfer (prepayment)'),
            'on_site' => __('On site'),
            'manual' => __('Bank transfer / manual'),
            'null' => __('Test payment'),
            'none' => __('No payment needed'),
            // Not an account but a route of the order, named in a type's list
            // of payment methods (ADR-0091).
            'invoice' => __('Invoice'),
            default => ucfirst($provider),
        };
    }
}
