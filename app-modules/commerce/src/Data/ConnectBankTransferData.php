<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Platform\Rules\VisibleBrand;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Connecting bank transfer for a brand (ADR-0071 point 1/6): which brand,
 * the button's own words, and the account. The account's rules are
 * `BankTransferDetailsData`'s — merged, never restated — so the connect
 * form and the in-place edit validate identically.
 */
#[TypeScript]
final class ConnectBankTransferData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly ?string $checkoutLabel,
        public readonly string $accountHolder,
        public readonly string $iban,
        public readonly ?string $bic,
        public readonly string $bankName,
        public readonly int $paymentWindowDays = BankTransferDetailsData::DEFAULT_PAYMENT_WINDOW_DAYS,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'brandId' => ['required', 'ulid', new VisibleBrand],
            'checkoutLabel' => ['nullable', 'string', 'max:80'],
            ...BankTransferDetailsData::rules(),
        ];
    }

    public function details(): BankTransferDetailsData
    {
        return new BankTransferDetailsData(
            accountHolder: $this->accountHolder,
            iban: $this->iban,
            bic: $this->bic,
            bankName: $this->bankName,
            paymentWindowDays: $this->paymentWindowDays,
        );
    }
}
