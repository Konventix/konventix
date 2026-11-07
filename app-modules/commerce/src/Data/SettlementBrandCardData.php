<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\SettlementProviders;
use Konventix\Platform\Models\Brand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One brand's card on the settlement accounts page (D-SEL-01): its live accounts and what it can still connect. */
#[TypeScript]
final class SettlementBrandCardData extends Data
{
    /**
     * @param  list<SettlementAccountCardData>  $accounts
     * @param  list<string>  $connectableProviders
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $accounts,
        #[LiteralTypeScriptType("Array<'stripe' | 'mollie' | 'unzer' | 'bank_transfer' | 'on_site'>")]
        public readonly array $connectableProviders,
        /** ADR-0081 point 3: nothing a payer can choose, so paid registrations and products cannot be checked out. */
        public readonly bool $takesNoPayment,
    ) {}

    /**
     * @param  Collection<int, Brand>  $brands  in the order the page lists them
     * @param  Collection<array-key, EloquentCollection<int, SettlementAccount>>  $accounts  the live accounts, grouped by brand id
     * @return list<self>
     */
    public static function ofBrands(Collection $brands, Collection $accounts, OfferedSettlementAccounts $offered): array
    {
        return array_values($brands
            ->map(static function (Brand $brand) use ($accounts, $offered): self {
                /** @var Collection<int, SettlementAccount> $brandAccounts */
                $brandAccounts = $accounts->get((string) $brand->getKey()) ?? collect();

                return new self(
                    id: (string) $brand->getKey(),
                    name: $brand->name,
                    accounts: array_values($brandAccounts
                        ->map(static fn (SettlementAccount $account): SettlementAccountCardData => SettlementAccountCardData::ofAccount($account))
                        ->all()),
                    connectableProviders: array_values(array_diff(
                        SettlementProviders::CONNECTABLE,
                        $brandAccounts->pluck('provider')->all(),
                    )),
                    takesNoPayment: $offered->forBrand((string) $brand->getKey())->isEmpty(),
                );
            })
            ->all());
    }
}
