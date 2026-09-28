<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a payer needs to pay by bank transfer (ADR-0071 point 5, spec
 * §5.1): the brand's account, the amount, the deadline and the payment
 * reference. Built by `Settlement\SettlementInstructions` only, so the
 * order page, the mails and the reversal mail cannot disagree.
 *
 * - `iban` is normalised (no spaces), for the copy button and the GiroCode;
 *   `ibanGrouped` is the same number in fours, for reading.
 * - `dueOn` is a calendar date (`Y-m-d`), null where no deadline applies
 *   (repaying a reversal states its own).
 * - `purpose` is the invoice number, or the order reference while the
 *   invoice is held for a missing address (`purposeIsInvoiceNumber`
 *   false) — the page then says the invoice follows.
 *
 * Only the brand's own account appears here — the details printed on every
 * invoice — and only for the payer of an order that awaits a transfer; the
 * settlement row itself is never a page prop.
 */
#[TypeScript]
final class BankTransferInstructionsData extends Data
{
    public function __construct(
        public readonly string $accountHolder,
        public readonly string $iban,
        public readonly string $ibanGrouped,
        public readonly ?string $bic,
        public readonly string $bankName,
        public readonly string $amount,
        public readonly string $currency,
        public readonly ?string $dueOn,
        public readonly string $purpose,
        public readonly bool $purposeIsInvoiceNumber,
    ) {}
}
