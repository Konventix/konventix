<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The payload of `commerce.order-confirmation-bank-transfer` and
 * `commerce.payment-reminder` (ADR-0071 point 5, spec §5.1): everything a
 * transfer needs, as preformatted strings. `iban` is grouped in fours for
 * reading; `dueOn` is the operator's date format, null where no deadline
 * applies; `invoiceNumber` is set only when the invoice PDF rides along as
 * an attachment, and `giroCodeAttached` says whether `girocode.svg` does
 * (none for a non-euro amount or an over-long holder), so the template
 * never promises an attachment it lacks.
 * The text block is the accessible form (ADR-0055 point 3); the GiroCode
 * and the PDF are attachments on top.
 */
#[TypeScript]
final class BankTransferMailData extends Data
{
    public function __construct(
        public readonly string $orderNumberShort,
        public readonly ?string $recipientName,
        public readonly string $accountHolder,
        public readonly string $iban,
        public readonly ?string $bic,
        public readonly string $bankName,
        public readonly string $amount,
        public readonly string $currency,
        public readonly ?string $dueOn,
        public readonly string $purpose,
        public readonly ?string $invoiceNumber,
        public readonly bool $giroCodeAttached,
        public readonly string $orderUrl,
        public readonly string $ordersUrl,
        /** F5b (ADR-0087): as on `OrderConfirmationMailData`, defaulted. */
        public readonly string $fulfillmentType = 'none',
        public readonly ?string $pickupPointName = null,
        public readonly ?string $pickupAddress = null,
        /** F5c: null until the order is paid; the mail then says the code follows. */
        public readonly ?string $pickupCode = null,
        /** F5c (D-COM-33): the highest minimum age among the goods, for the photo-ID line. */
        public readonly ?int $minimumAge = null,
    ) {}
}
