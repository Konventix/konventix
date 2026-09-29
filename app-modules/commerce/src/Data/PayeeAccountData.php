<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;

/**
 * The account an open invoice asks the payer to transfer to (ADR-0071
 * point 5) — the brand's `bank_transfer` row as it stood at issuance,
 * normalised (IBAN without spaces, BIC upper case or null). Cast onto
 * `invoices.payee_account`; the PDF, the XML and the order page's block
 * read this snapshot, never the live row.
 */
final class PayeeAccountData extends Data
{
    public function __construct(
        public readonly string $accountHolder,
        public readonly string $iban,
        public readonly ?string $bic,
        public readonly string $bankName,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     */
    public static function ofBankTransferDetails(BankTransferDetailsData $details): self
    {
        $normalised = $details->toDetails();

        return new self(
            accountHolder: $normalised['account_holder'],
            iban: $normalised['iban'],
            bic: $normalised['bic'],
            bankName: $normalised['bank_name'],
        );
    }

    /**
     * The IBAN in groups of four, the way a person reads and types it.
     */
    public function ibanGrouped(): string
    {
        return trim(chunk_split($this->iban, 4, ' '));
    }
}
