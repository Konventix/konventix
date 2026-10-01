<?php

declare(strict_types=1);

namespace Konventix\Registration\Data\Imports;

use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * One external ticket, imported as a confirmed registration. `account` and
 * `registrationType` are the references the account and type imports
 * recorded; `at` is when the ticket was bought (UTC).
 */
final class ImportRegistrationData extends Data
{
    public function __construct(
        #[Required, StringType, Max(191)] public readonly string $reference,
        #[Required, StringType, Max(191)] public readonly string $account,
        #[Required, StringType, Max(191)] public readonly string $registrationType,
        public readonly string $at,
        public readonly string $paymentStatus,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'at' => ['required', 'date'],
            'paymentStatus' => ['required', 'in:paid,none'],
        ];
    }
}
