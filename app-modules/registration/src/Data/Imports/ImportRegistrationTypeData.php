<?php

declare(strict_types=1);

namespace Konventix\Registration\Data\Imports;

use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Date;
use Spatie\LaravelData\Attributes\Validation\IntegerType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * One external offer, imported as a registration type. The price is declared
 * net with a gross display (the source's number goes through unchanged); the
 * grants are `GrantData`'s own shape and name this environment's category
 * ULIDs, never slugs (spec §5.4).
 */
final class ImportRegistrationTypeData extends Data
{
    /**
     * @param  numeric-string  $unitAmountNet
     * @param  list<GrantData>  $grants
     */
    public function __construct(
        #[Required, StringType, Max(191)] public readonly string $reference,
        #[Required, StringType, Max(255)] public readonly string $name,
        #[Required] public readonly RegistrationSettlement $settlement,
        #[Required] public readonly RegistrationVisibility $visibility,
        #[Required] public readonly RegistrationApproval $approval,
        #[Required] public readonly ConfirmationGate $confirmationGate,
        #[Required, Regex('/^\d+(\.\d{1,2})?$/')] public readonly string $unitAmountNet,
        #[Required] public readonly TaxClass $taxClass,
        #[Nullable, Date] public readonly ?string $salesStart = null,
        #[Nullable, Date] public readonly ?string $salesEnd = null,
        #[Nullable, IntegerType, Min(1), Max(100)] public readonly ?int $maxQuantityPerRegistration = null,
        /** @var list<GrantData> */
        #[DataCollectionOf(GrantData::class)] public readonly array $grants = [],
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'salesStart' => ['nullable', 'date'],
            'salesEnd' => ['nullable', 'date', 'after:salesStart'],
            'maxQuantityPerRegistration' => ['nullable', 'integer', 'min:1', 'max:100'],
            'grants' => ['sometimes', 'array'],
        ];
    }
}
