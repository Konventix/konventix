<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data\Imports;

use Closure;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;

/**
 * One external purchase, imported as one paid order of the buyer's account.
 * `payer` is the account reference, each line's `registration` the ticket
 * reference; `at` is when it was paid (UTC); `expectedGross` is what the
 * source says was paid, checked against Commerce's own computation.
 */
final class ImportOrderData extends Data
{
    /**
     * @param  array<int, ImportOrderLineData>  $lines
     */
    public function __construct(
        #[Required, StringType, Max(191)] public readonly string $reference,
        #[Required, StringType, Max(191)] public readonly string $payer,
        public readonly string $at,
        public readonly string $provider,
        public readonly ?string $transactionId,
        public readonly string $expectedGross,
        /** @var array<int, ImportOrderLineData> */
        #[DataCollectionOf(ImportOrderLineData::class)]
        public readonly array $lines,
    ) {}

    /**
     * @return array<string, array<int, string|Closure>>
     */
    public static function rules(): array
    {
        return [
            // An explicit offset or Z, and not in the future (see ImportRegistrationData).
            'at' => ['required', 'date', 'regex:/(Z|[+-]\\d{2}:?\\d{2})$/i', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && strtotime($value) !== false && strtotime($value) > now()->addMinutes(5)->getTimestamp()) {
                    $fail('The time must not be in the future.');
                }
            }],
            'provider' => ['required', 'in:paypal,stripe,cash'],
            'transactionId' => ['nullable', 'string', 'max:191'],
            'expectedGross' => ['required', 'string', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
        ];
    }
}
