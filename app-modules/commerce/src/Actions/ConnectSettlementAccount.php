<?php

declare(strict_types=1);

namespace Konventix\Commerce\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\SettlementAccountConnected;
use Konventix\Commerce\Events\SettlementAccountDetailsChanged;
use Konventix\Commerce\Exceptions\BrandAlreadyHasLiveProviderException;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Creates a brand's settlement account (ADR-0007). One live account per
 * provider — the database enforces it with a partial unique index on
 * `(brand_id, provider)`, and this action refuses first so the operator
 * gets a reasoned message instead of a constraint violation (ADR-0046): a
 * brand may connect several providers at once, but never two live accounts
 * of the same one. The index names no account id, so a Stripe row carrying
 * none (ADR-0058 point 3) is as unique as any other.
 *
 * Every provider connects in one step now: Mollie and Unzer against the
 * brand's own key, Stripe as a plain enablement flag on the account this
 * instance already holds — the `$connected = false` half that used to wait
 * for Stripe's hosted onboarding has no caller left and is gone with it.
 */
final class ConnectSettlementAccount implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageSettlementAccount;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, (string) ($arguments[0] ?? $arguments['brandId'] ?? ''));
    }

    /**
     * @param  array<string, string>|null  $credentials
     * @param  array<string, mixed>|null  $details  ADR-0071 point 6: a deferred provider's plain details
     */
    public function handle(
        string $brandId,
        string $provider,
        ?string $label = null,
        ?string $providerAccountId = null,
        ?array $credentials = null,
        ?string $checkoutLabel = null,
        ?string $statementDescriptorSuffix = null,
        ?array $details = null,
    ): SettlementAccount {
        return DB::transaction(function () use ($brandId, $provider, $label, $providerAccountId, $credentials, $checkoutLabel, $statementDescriptorSuffix, $details): SettlementAccount {
            $live = SettlementAccount::liveAccountsFor($brandId)->firstWhere('provider', $provider);

            if ($live !== null) {
                throw BrandAlreadyHasLiveProviderException::for($brandId, $provider);
            }

            $account = new SettlementAccount([
                'provider' => $provider,
                'label' => $label,
                'checkout_label' => $checkoutLabel,
                'statement_descriptor_suffix' => $statementDescriptorSuffix,
                'provider_account_id' => $providerAccountId,
                'credentials' => $credentials,
                'details' => $details,
                'connected_at' => now(),
            ]);
            // brand_id explicit, not ambient context (ADR-0010): connecting
            // happens on the operator admin host.
            $account->forceFill(['brand_id' => $brandId])->save();

            event(new SettlementAccountConnected(
                settlementAccountId: $account->id,
                brandId: $brandId,
                provider: $provider,
                connectedAt: $account->connected_at->toIso8601String(),
                ibanMasked: SettlementAccountDetailsChanged::maskIban($details['iban'] ?? null),
            ));

            return $account;
        });
    }
}
