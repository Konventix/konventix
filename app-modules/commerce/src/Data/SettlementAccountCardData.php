<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementProviders;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One settlement account on the console's card (ADR-0046). `details` is the
 * one place a deferred row's bank or door details are read (ADR-0071 point 6):
 * every payer-facing prop goes through {@see CheckoutAccountData}, which has no
 * such field. `connectedAt` is a calendar day, not an instant.
 */
#[TypeScript]
final class SettlementAccountCardData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly ?string $label,
        public readonly ?string $checkoutLabel,
        public readonly ?string $statementDescriptorSuffix,
        public readonly ?string $providerAccountId,
        public readonly ?string $connectedAt,
        public readonly bool $offered,
        public readonly BankTransferDetailsData|OnSiteDetailsData|null $details,
    ) {}

    public static function ofAccount(SettlementAccount $account): self
    {
        return new self(
            id: $account->id,
            provider: $account->provider,
            label: $account->label,
            checkoutLabel: $account->checkout_label,
            statementDescriptorSuffix: $account->statement_descriptor_suffix,
            providerAccountId: $account->provider_account_id,
            connectedAt: $account->connected_at?->toDateString(),
            offered: $account->isOffered(),
            details: match ($account->provider) {
                SettlementProviders::BANK_TRANSFER => BankTransferDetailsData::ofDetails($account->details ?? []),
                SettlementProviders::ON_SITE => OnSiteDetailsData::ofDetails($account->details ?? []),
                default => null,
            },
        );
    }
}
