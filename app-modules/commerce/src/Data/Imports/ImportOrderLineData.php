<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data\Imports;

use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * One order line: the ticket's registration (by the reference the
 * registration import recorded), its label and net price.
 */
final class ImportOrderLineData extends Data
{
    public function __construct(
        #[Required, StringType, Max(191)] public readonly string $registration,
        #[Required, StringType, Max(191)] public readonly string $label,
        #[Required, StringType, Regex('/^\d{1,8}(\.\d{1,2})?$/')] public readonly string $unitAmountNet,
        #[Required, StringType, In(['standard', 'reduced'])] public readonly string $taxClass,
    ) {}
}
