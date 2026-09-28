<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The payload of `commerce.payment-received` (spec §5.1, ruling A1): an
 * open invoice the payer already holds, now paid. `receivedOn` is the
 * payment day on the brand's clock; `paidVia` the settlement label
 * (`ProviderLabels`) in the recipient's locale; `invoiceNumber` the
 * Rechnung that is now paid, null when no invoice was marked paid by this
 * payment (a booked transfer repaying a reversed order, or one whose
 * Rechnung is withheld): the mail then names the order reference alone.
 */
#[TypeScript]
final class PaymentReceivedMailData extends Data
{
    public function __construct(
        public readonly string $orderNumberShort,
        public readonly ?string $recipientName,
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $receivedOn,
        public readonly string $paidVia,
        public readonly ?string $invoiceNumber,
        public readonly string $orderUrl,
        public readonly string $ordersUrl,
    ) {}
}
