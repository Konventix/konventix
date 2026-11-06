<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\SettlementAccount;
use Spatie\LaravelData\Data;

/**
 * A brand's settlement account as the token API lists it (#744, operator
 * decision 2026-11-06): which provider the brand sells through and whether it
 * is offered. Nothing that says where money goes: no bank details (a deferred
 * account's `details`), no provider account id and no credential, ever.
 */
final class CommerceSettlementAccountData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
        public readonly string $provider,
        public readonly ?string $label,
        public readonly ?string $checkoutLabel,
        public readonly ?string $connectedAt,
        public readonly bool $offered,
    ) {}

    public static function ofModel(SettlementAccount $account): self
    {
        return new self(
            id: (string) $account->getKey(),
            brandId: (string) $account->brand_id,
            provider: $account->provider,
            label: $account->label,
            checkoutLabel: $account->checkout_label,
            connectedAt: $account->connected_at?->toDateString(),
            offered: $account->isOffered(),
        );
    }
}
