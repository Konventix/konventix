<?php

declare(strict_types=1);

namespace Konventix\Commerce\Orders;

use Konventix\Commerce\Coupons\OrderDiscounts;
use Konventix\Commerce\Data\CommerceOrderBillingPartyData;
use Konventix\Commerce\Data\CommerceOrderCreditNoteData;
use Konventix\Commerce\Data\CommerceOrderDetailData;
use Konventix\Commerce\Data\CommerceOrderDetailOrderData;
use Konventix\Commerce\Data\CommerceOrderInvoiceData;
use Konventix\Commerce\Data\CommerceOrderInvoicePartyData;
use Konventix\Commerce\Data\CommerceOrderLegacyData;
use Konventix\Commerce\Data\CommerceOrderPaymentData;
use Konventix\Commerce\Data\OrderCreditLineData;
use Konventix\Commerce\Data\OrderReversalData;
use Konventix\Commerce\Data\UnappliedPaymentData;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Queries\OrderCreditedLinesQuery;
use Konventix\Commerce\Queries\OrderCreditNotesQuery;
use Konventix\Commerce\Queries\OrderInvoicesQuery;
use Konventix\Commerce\Queries\OrderLineDiscountsQuery;
use Konventix\Commerce\Queries\OrderLinesQuery;
use Konventix\Commerce\Queries\OrderPaymentsQuery;
use Konventix\Commerce\Queries\OrderReversalsQuery;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Tax\GermanVat;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * One order end to end (#744): the seven Queries the console's order page used
 * to assemble in its controller, in one place, so the page and
 * `GET /v1/brands/{brand}/orders/{order}` read the same thing.
 *
 * Every read is a Query of the module, dispatched (the capability and the
 * brand reach live there). The order itself is found by the caller through
 * `OrdersQuery`.
 */
final readonly class OrderDetailReader
{
    public function __construct(private PaymentWindow $window) {}

    /**
     * @param  list<string>  $brandIds  the reach the caller's brand scope allows
     */
    public function read(ActionDispatcher $dispatcher, Order $model, array $brandIds, string $brandName): CommerceOrderDetailData
    {
        $orderId = (string) $model->getKey();

        /** @var Invoice|null $invoice */
        $invoice = $dispatcher->query(OrderInvoicesQuery::class, $brandIds)->where('order_id', $orderId)->first();

        $provider = OrderConsoleFigures::providerByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), [$orderId])->get($orderId);
        $method = OrderConsoleFigures::methodByOrder($dispatcher->query(OrderPaymentsQuery::class, $brandIds), [$orderId])->get($orderId);

        // ADR-0057 point 9 / #6: a succeeded payment on an order that is not
        // paid. What to do about it is the operator's decision, so the page
        // states the fact and offers no button.
        /** @var Payment|null $unapplied */
        $unapplied = $dispatcher->query(OrderPaymentsQuery::class, $brandIds)
            ->unapplied()
            ->where('order_id', $orderId)
            ->orderByDesc('received_at')
            ->first();

        $lines = $dispatcher->query(OrderLinesQuery::class, $brandIds)
            ->where('order_id', $orderId)
            ->orderBy('position')
            ->get();

        $creditedQuantities = OrderConsoleFigures::creditedQuantities(
            $dispatcher->query(OrderCreditedLinesQuery::class, $brandIds),
            $model->brand_id,
            array_values($lines->map(fn (OrderLine $line): string => (string) $line->getKey())->all()),
        );

        // The variants whose goods were sold with a deposit line (D-COM-26;
        // `OrderLine::KIND_DEPOSIT`, spelled out here because a controller
        // does not reach a model's members, ADR-0015).
        $depositRefs = array_values($lines->where('settles_kind', 'deposit')->pluck('settles_ref')->all());

        // Spec §9: each line's coupon allowances and codes.
        $discounts = OrderDiscounts::ofRows($dispatcher->query(OrderLineDiscountsQuery::class, $brandIds)
            ->whereIn('order_line_discounts.order_line_id', $lines->modelKeys())
            ->get());

        $party = $model->billing_party;

        return new CommerceOrderDetailData(
            order: new CommerceOrderDetailOrderData(
                id: $orderId,
                brandId: (string) $model->brand_id,
                brand: $brandName,
                settlesType: (string) $model->settles_type,
                settlesId: (string) $model->settles_id,
                status: $model->status->value,
                currency: $model->currency,
                totalNet: (string) $model->total_net,
                totalTax: (string) $model->total_tax,
                totalGross: (string) $model->total_gross,
                taxTreatment: $model->tax_treatment->value,
                provider: $provider,
                providerLabel: $provider === null ? null : ProviderLabels::labelFor($provider),
                method: $method?->value,
                methodLabel: $method?->label(),
                brandToday: $this->window->brandToday($model->brand_id),
                settlementDueOn: $model->settlement_due_on?->toDateString(),
                remindedAt: $model->settlement_reminded_at?->toIso8601String(),
                paidAt: $model->paid_at?->toIso8601String(),
                createdAt: $model->created_at?->toIso8601String(),
                stockNote: $model->stock_note === null ? null : (string) __('Stock not released - check handed-out items'),
                legacy: $model->isLegacy() ? new CommerceOrderLegacyData($model->legacy_source, $model->legacy_reference) : null,
                billingAddressRequired: GermanVat::requiresBillingAddress($model->total_gross),
                billingParty: $party === null ? null : new CommerceOrderBillingPartyData(
                    organizationName: $party->organizationName,
                    recipientName: $party->recipientName,
                    email: $party->email,
                    addressLine: $party->addressLine,
                    postalCode: $party->postalCode,
                    city: $party->city,
                    countryCode: $party->countryCode,
                    vatId: $party->vatId,
                    hasPostalAddress: $party->hasPostalAddress(),
                ),
            ),
            lines: array_values($lines->map(fn (OrderLine $line): OrderCreditLineData => OrderCreditLineData::ofLine(
                $line,
                $creditedQuantities[$line->getKey()] ?? 0,
                $discounts->forLine((string) $line->getKey()),
                // D-COM-26: a goods line sold with a deposit takes it along.
                $line->settles_kind === 'product' && in_array($line->settles_ref, $depositRefs, true),
            ))->all()),
            invoice: $invoice === null ? null : new CommerceOrderInvoiceData(
                id: (string) $invoice->getKey(),
                number: $invoice->invoice_number,
                issuedOn: $invoice->issued_on->toDateString(),
                dueOn: $invoice->due_on->toDateString(),
                totalGross: (string) $invoice->total_gross,
                documentReady: $invoice->document_path !== null,
                billingParty: new CommerceOrderInvoicePartyData(
                    name: $invoice->billing_party->displayName(),
                    email: $invoice->billing_party->email,
                    city: $invoice->billing_party->city,
                    countryCode: $invoice->billing_party->countryCode,
                    vatId: $invoice->billing_party->vatId,
                ),
            ),
            payments: array_values($dispatcher->query(OrderPaymentsQuery::class, $brandIds)
                ->where('order_id', $orderId)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (Payment $payment): CommerceOrderPaymentData => CommerceOrderPaymentData::ofPayment($payment))
                ->all()),
            // ADR-0057 point 8. Every row the order has, withdrawn disputes
            // included: the console is where an operator reconstructs what
            // the provider did, and a won dispute is part of that story —
            // unlike the index list, which shows only what is still owed.
            reversals: array_values($dispatcher->query(OrderReversalsQuery::class, $brandIds)
                ->where('order_id', $orderId)
                ->orderByDesc('occurred_at')
                ->get()
                ->map(fn (PaymentReversal $reversal): OrderReversalData => OrderReversalData::ofReversal($reversal))
                ->all()),
            unappliedPayment: $unapplied === null ? null : UnappliedPaymentData::ofPayment($unapplied),
            creditNotes: array_values($dispatcher->query(OrderCreditNotesQuery::class, $brandIds)
                ->where('order_id', $orderId)
                ->orderByDesc('created_at')
                ->get()
                ->map(fn (CreditNote $note): CommerceOrderCreditNoteData => CommerceOrderCreditNoteData::ofNote($note))
                ->all()),
        );
    }
}
