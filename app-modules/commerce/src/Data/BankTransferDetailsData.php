<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Rules\Iban;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A brand's bank account on its `bank_transfer` row (ADR-0071 point 6) —
 * the single source of the rules, the console props and the TS type
 * (ADR-0009). Stored as `settlement_accounts.details` in snake case through
 * `toDetails()`, read back through `ofDetails()` (`of*`, never `from*`:
 * .ai/rules/data.md).
 *
 * `paymentWindowDays` is how long after placement the transfer is due —
 * shown to the payer, never enforced (ADR-0071 point 7). 1–60, default 7.
 * 70 characters for holder and bank name is the EPC QR code's own limit
 * (EPC069-12), which #358 renders from these fields.
 */
#[TypeScript]
final class BankTransferDetailsData extends Data
{
    public const int DEFAULT_PAYMENT_WINDOW_DAYS = 7;

    public function __construct(
        public readonly string $accountHolder,
        public readonly string $iban,
        public readonly ?string $bic,
        public readonly string $bankName,
        public readonly int $paymentWindowDays = self::DEFAULT_PAYMENT_WINDOW_DAYS,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'accountHolder' => ['required', 'string', 'max:70'],
            'iban' => ['required', 'string', 'max:42', new Iban],
            'bic' => ['nullable', 'string', 'regex:/^[A-Za-z]{6}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?$/'],
            'bankName' => ['required', 'string', 'max:70'],
            'paymentWindowDays' => ['required', 'integer', 'between:1,60'],
        ];
    }

    /**
     * @return array{account_holder: string, iban: string, bic: string|null, bank_name: string, payment_window_days: int}
     */
    public function toDetails(): array
    {
        $bic = $this->bic === null ? '' : strtoupper(trim($this->bic));

        return [
            'account_holder' => trim($this->accountHolder),
            'iban' => Iban::normalise($this->iban),
            'bic' => $bic === '' ? null : $bic,
            'bank_name' => trim($this->bankName),
            'payment_window_days' => $this->paymentWindowDays,
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function ofDetails(array $details): self
    {
        $window = $details['payment_window_days'] ?? null;

        return new self(
            accountHolder: is_string($details['account_holder'] ?? null) ? $details['account_holder'] : '',
            iban: is_string($details['iban'] ?? null) ? $details['iban'] : '',
            bic: is_string($details['bic'] ?? null) ? $details['bic'] : null,
            bankName: is_string($details['bank_name'] ?? null) ? $details['bank_name'] : '',
            paymentWindowDays: is_int($window) ? $window : (is_numeric($window) ? (int) $window : self::DEFAULT_PAYMENT_WINDOW_DAYS),
        );
    }
}
