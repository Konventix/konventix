<?php

declare(strict_types=1);

namespace Konventix\Commerce\Pricing;

use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Platform\Data\PaymentMethodOptionData;
use Konventix\Platform\Pricing\PaymentMethodCatalogue;
use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * Commerce's answer to Platform's `PaymentMethodCatalogue` (ADR-0091 point
 * 5): what a ticket type may enable, for the registration-type editor.
 *
 * Every connectable provider, in `SettlementProviders::CONNECTABLE` order,
 * labelled the way an invoice names it (`ProviderLabels`), and marked
 * `connected` when the brand offers it to a payer right now — the same
 * answer the checkout reads (`OfferedSettlementAccounts::forBrand()`: live,
 * offered, backed by a hosted or deferred adapter). A provider that is not
 * may still be ticked on a type; it is offered once the brand connects it
 * (design §10, Q5). Invoice comes last and is never `connected`: it is a
 * route of the order, not an account (ADR-0081 point 1).
 *
 * Reads by the given brand id: the editor runs on the operator console,
 * which resolves no brand (ADR-0029), and `liveAccountsFor()` escapes the
 * scope itself. `bind`, not `singleton`, like the other Pricing answers.
 */
final class SettlementPaymentMethodCatalogue implements PaymentMethodCatalogue
{
    public function __construct(private readonly OfferedSettlementAccounts $offered) {}

    /**
     * @return list<PaymentMethodOptionData>
     */
    public function forBrand(string $brandId): array
    {
        $connected = $this->offered->forBrand($brandId)
            ->map(fn (SettlementAccount $account): string => $account->provider)
            ->all();

        $options = array_map(
            static fn (string $provider): PaymentMethodOptionData => new PaymentMethodOptionData(
                key: $provider,
                label: ProviderLabels::labelFor($provider),
                connected: in_array($provider, $connected, true),
            ),
            SettlementProviders::CONNECTABLE,
        );

        $options[] = new PaymentMethodOptionData(
            key: PaymentMethodKeys::INVOICE,
            label: __('Invoice'),
            connected: false,
        );

        return $options;
    }
}
