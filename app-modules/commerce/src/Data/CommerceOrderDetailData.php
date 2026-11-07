<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One order end to end: the order, its lines with what is left of each to
 * credit, the invoice, payment attempts, reversals, unapplied money and credit
 * notes (#744). The console's order page and the token API read the very same
 * `Orders\OrderDetailReader` result, so the page and the endpoint cannot
 * disagree; the page's property names are this class's.
 */
#[TypeScript]
final class CommerceOrderDetailData extends Data
{
    public function __construct(
        public readonly CommerceOrderDetailOrderData $order,
        /** @var list<OrderCreditLineData> */
        #[DataCollectionOf(OrderCreditLineData::class)]
        public readonly array $lines,
        public readonly ?CommerceOrderInvoiceData $invoice,
        /** @var list<CommerceOrderPaymentData> */
        #[DataCollectionOf(CommerceOrderPaymentData::class)]
        public readonly array $payments,
        /** @var list<OrderReversalData> */
        #[DataCollectionOf(OrderReversalData::class)]
        public readonly array $reversals,
        public readonly ?UnappliedPaymentData $unappliedPayment,
        /** @var list<CommerceOrderCreditNoteData> */
        #[DataCollectionOf(CommerceOrderCreditNoteData::class)]
        public readonly array $creditNotes,
    ) {}
}
