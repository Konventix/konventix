<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\BookkeepingSettings;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The operator's bookkeeping export settings (ADR-0040, #744): the DATEV
 * consultant and client numbers and the ledger accounts the export books to.
 * Account numbers of the chart of accounts, never a bank account. One shape for
 * the read, the replace and the console form's rules.
 */
#[TypeScript]
final class CommerceBookkeepingSettingsData extends Data
{
    public function __construct(
        #[Nullable, IntegerType, Min(1), Max(9999999)]
        public readonly ?int $consultantNumber,
        #[Nullable, IntegerType, Min(1), Max(99999)]
        public readonly ?int $clientNumber,
        #[Required, IntegerType, Min(4), Max(8)]
        public readonly int $glAccountLength,
        #[Required, StringType, Max(9), Regex('/^\d+$/')]
        public readonly string $debtorAccount,
        #[Required, StringType, Max(9), Regex('/^\d+$/')]
        public readonly string $revenueStandard,
        #[Required, StringType, Max(9), Regex('/^\d+$/')]
        public readonly string $revenueReduced,
        #[Required, StringType, Max(9), Regex('/^\d+$/')]
        public readonly string $revenueReverseCharge,
        #[Required, StringType, Max(9), Regex('/^\d+$/')]
        public readonly string $revenueSmallBusiness,
    ) {}

    public static function ofModel(BookkeepingSettings $settings): self
    {
        return new self(
            consultantNumber: $settings->consultant_number,
            clientNumber: $settings->client_number,
            glAccountLength: $settings->gl_account_length,
            debtorAccount: (string) $settings->debtor_account,
            revenueStandard: (string) $settings->revenue_standard,
            revenueReduced: (string) $settings->revenue_reduced,
            revenueReverseCharge: (string) $settings->revenue_reverse_charge,
            revenueSmallBusiness: (string) $settings->revenue_small_business,
        );
    }

    /**
     * The attributes `SaveBookkeepingSettings` takes (its snake_case keys).
     *
     * @return array<string, mixed>
     */
    public function toAttributes(): array
    {
        return [
            'consultant_number' => $this->consultantNumber,
            'client_number' => $this->clientNumber,
            'gl_account_length' => $this->glAccountLength,
            'debtor_account' => $this->debtorAccount,
            'revenue_standard' => $this->revenueStandard,
            'revenue_reduced' => $this->revenueReduced,
            'revenue_reverse_charge' => $this->revenueReverseCharge,
            'revenue_small_business' => $this->revenueSmallBusiness,
        ];
    }
}
