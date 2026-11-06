<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\SettlementAdapter;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One settlement account offered to the payer on the checkout page
 * (ADR-0046): which provider it is, and the label its button shows — the
 * operator's own words, or the adapter's default (`checkoutLabel()`).
 *
 * Since #619 also the invoice chosen at checkout (ADR-0091 point 2), which is
 * no account: `id` and `provider` are both `invoice`, the method key step one
 * posts (`ofInvoice()`).
 */
#[TypeScript]
final class CheckoutAccountData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $provider,
        public readonly string $label,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     */
    public static function ofAccount(SettlementAccount $account, SettlementAdapter $adapter): self
    {
        return new self(
            id: $account->id,
            provider: $account->provider,
            label: $account->checkoutLabel($adapter),
        );
    }

    /**
     * Each account of the choice list, in the order given, with its adapter's label.
     *
     * @param  iterable<SettlementAccount>  $accounts
     * @return list<self>
     */
    public static function ofAccounts(iterable $accounts, SettlementAdapterRegistry $registry): array
    {
        $rows = [];

        foreach ($accounts as $account) {
            $rows[] = self::ofAccount($account, $registry->forProvider($account->provider));
        }

        return $rows;
    }

    /**
     * The invoice on the choice list, named with the terms its Rechnung will
     * carry (`InvoiceRoute::termsDaysOf()`).
     */
    public static function ofInvoice(int $termsDays): self
    {
        return new self(
            id: InvoiceRoute::KEY,
            provider: InvoiceRoute::KEY,
            label: InvoiceRoute::label($termsDays),
        );
    }
}
