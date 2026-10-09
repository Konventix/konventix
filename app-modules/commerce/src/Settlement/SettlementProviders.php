<?php

declare(strict_types=1);

namespace Konventix\Commerce\Settlement;

use Konventix\Commerce\Models\SettlementAccount;

/**
 * The provider names and the card-statement rule the settlement console
 * speaks in, re-exported from `SettlementAccount` (which stays the single
 * source) so a controller can name them without naming a model — the
 * ADR-0015 architecture test forbids `<Model>::` in controllers.
 */
final class SettlementProviders
{
    public const string STRIPE = SettlementAccount::PROVIDER_STRIPE;

    public const string MOLLIE = SettlementAccount::PROVIDER_MOLLIE;

    public const string UNZER = SettlementAccount::PROVIDER_UNZER;

    public const string BANK_TRANSFER = SettlementAccount::PROVIDER_BANK_TRANSFER;

    public const string ON_SITE = SettlementAccount::PROVIDER_ON_SITE;

    /**
     * Every provider a brand may connect (ADR-0046), in the order the console
     * offers them.
     *
     * @var list<string>
     */
    public const array CONNECTABLE = [
        self::STRIPE,
        self::MOLLIE,
        self::UNZER,
        self::BANK_TRANSFER,
        self::ON_SITE,
    ];

    public const int STATEMENT_DESCRIPTOR_SUFFIX_MAX = SettlementAccount::STATEMENT_DESCRIPTOR_SUFFIX_MAX;

    public const string STATEMENT_DESCRIPTOR_SUFFIX_PATTERN = SettlementAccount::STATEMENT_DESCRIPTOR_SUFFIX_PATTERN;
}
