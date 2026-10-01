<?php

declare(strict_types=1);

namespace Konventix\Registration\Data\Imports;

use Closure;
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
     * @return array<string, array<int, string|Closure>>
     */
    public static function rules(): array
    {
        return [
            // An explicit offset or Z, and not in the future. The controller leaves the clock
            // unfrozen for such an item, so now() here is the real time; for a valid one the
            // clock stands at `at` and the bound holds trivially.
            'at' => ['required', 'date', 'regex:/(Z|[+-]\\d{2}:?\\d{2})$/i', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strtotime($value) !== false && strtotime($value) > now()->addMinutes(5)->getTimestamp()) {
                    $fail('The time must not be in the future.');
                }
            }],
            'paymentStatus' => ['required', 'in:paid,none'],
        ];
    }
}
