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
 *
 * F5b/F5c (ADR-0087): the order's pickup passage — `fulfillmentType`,
 * `pickupPointName`, `pickupAddress`, the `pickupCode` the payment just made
 * and the `minimumAge` of the goods — defaulted, additive.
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
        public readonly string $fulfillmentType = 'none',
        public readonly ?string $pickupPointName = null,
        public readonly ?string $pickupAddress = null,
        public readonly ?string $pickupCode = null,
        public readonly ?int $minimumAge = null,
    ) {}
}
