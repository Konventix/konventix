<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Coupons\LineDiscounts;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\TaxTreatment;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Settlement\ProviderLabels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One order on its own page, `/my/orders/{order}` (ADR-0009, ADR-0044;
 * bugfix round 2026-09-21, Task 3) — where every hosted checkout lands
 * afterwards, whichever way it ended.
 *
 * `MyOrderData`'s fields exactly, so the list and the page can never name
 * a different pay link or a different invoice, plus what a landing page
 * has to say that a list row does not:
 *
 * - `totalNet`/`totalTax` beside the gross — the same three figures the
 *   pay pages print;
 * - `paymentStatus`, the *latest* attempt's state, which is what decides
 *   between "Payment received", "Waiting for the payment confirmation from
 *   the provider" and "Pay now" on a page reached from a provider's return
 *   URL. Every adapter takes one URL for success, cancel and failure by
 *   contract (`ProvidesHostedCheckout`), so the page branches on the
 *   order's state, never on the way it was reached — and the page never
 *   decides payment truth, it displays what the webhook has written;
 * - `paidAt`, an ISO-8601 instant, for the paid banner;
 * - `billingParty`, who the invoice addresses — null on an order booked by
 *   hand or placed before ADR-0048, and on a sale settled outside this
 *   instance (#295), which this instance never invoices;
 * - `repayDueOn`, a calendar date (ADR-0057 point 4) for a reversed order,
 *   null for every other status;
 * - `settledExternally`, passed through from the summary (#295);
 * - `awaitingSettlementVia`, `bankTransfer`, `giroCodeSvg`, `onSite` —
 *   ADR-0071: an order waiting for a transfer or a door payment says how
 *   to pay it, from `Settlement\SettlementInstructions`;
 * - `invoiceFollows` — the transfer reference is the order reference while
 *   the invoice is held for an address (no invoice row issued at all), so
 *   the page says the invoice follows; never once any invoice exists — a
 *   reversed order repaid by transfer (ADR-0057) or a Storno'd one already
 *   has its invoice;
 * - `settlementOverdue` — the transfer's due day has passed in the brand's
 *   own calendar. Display only: the order stays open and the page keeps
 *   the instructions (spec §5.1).
 */
#[TypeScript]
final class MyOrderDetailData extends Data
{
    /**
     * @param  list<MyOrderLineData>  $lines
     * @param  list<MyCreditNoteData>  $creditNotes
     */
    public function __construct(
        public readonly string $id,
        public readonly string $placedAt,
        public readonly string $settlesType,
        public readonly string $settlesId,
        public readonly string $settlesLabel,
        public readonly OrderStatus $status,
        public readonly string $currency,
        public readonly string $totalNet,
        public readonly string $totalTax,
        public readonly string $totalGross,
        /**
         * The §19 UStG election as settlement resolved it for this order
         * (#244): under it the total carries no VAT at all and the page
         * owes the statutory note rather than "incl. VAT". Read off the
         * order's own `tax_treatment` snapshot — the treatment, never a
         * zero tax total, and never recomputed here (ADR-0031).
         */
        public readonly bool $smallBusinessScheme,
        public readonly ?string $invoiceNumber,
        public readonly bool $invoicePaid,
        public readonly ?string $payUrl,
        public readonly ?string $documentUrl,
        public readonly array $lines,
        public readonly array $creditNotes,
        public readonly ?PaymentStatus $paymentStatus,
        public readonly ?string $paidAt,
        public readonly ?BillingPartyData $billingParty,
        public readonly ?string $repayDueOn,
        public readonly ?MySettledExternallyData $settledExternally = null,
        /**
         * ADR-0071: the deferred provider this order waits on
         * (`bank_transfer` or `on_site`), null for every other state.
         */
        public readonly ?string $awaitingSettlementVia = null,
        /** Spec §5.1: how to pay by transfer — null unless awaiting one. */
        public readonly ?BankTransferInstructionsData $bankTransfer = null,
        /** The GiroCode for `bankTransfer`, inline SVG; null without one or for a non-euro amount. */
        public readonly ?string $giroCodeSvg = null,
        /** Spec §5.2: how to pay at the entrance — null unless awaiting it. */
        public readonly ?OnSiteInstructionsData $onSite = null,
        public readonly bool $invoiceFollows = false,
        public readonly bool $settlementOverdue = false,
        /** Spec §11: the list-price subtotal, null when no coupon applies. */
        public readonly ?string $subtotalGross = null,
        /** @var list<array{code: string, discountGross: string}> one row per code */
        public readonly array $coupons = [],
        /** #359: who settled a paid order, e.g. "Stripe" or "Bank transfer / manual". */
        public readonly ?string $paymentProviderLabel = null,
        /** #359: the booked method ("Cash", "Card terminal (SumUp)"), null when none was booked. */
        public readonly ?string $paymentMethodLabel = null,
        /** #359: the reference the booking carries, where there is one. */
        public readonly ?string $paymentReference = null,
        /**
         * F5b (ADR-0087): how the goods are collected — the event's pickup
         * point as it is now, or the operator's address; null for an order
         * with nothing to collect.
         */
        public readonly ?FulfillmentData $fulfillment = null,
        /**
         * F5c (ADR-0087 point 5): the pickup code, its QR and where the goods
         * stand — only for a paid order that has goods to collect.
         */
        public readonly ?MyPickupData $pickup = null,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md). Built on
     * `MyOrderData::ofOrder()` rather than beside it, so the signed invoice
     * link, the pay link and the credit-note links are minted by exactly one
     * piece of code.
     *
     * @param  list<CreditNote>  $creditNotes
     */
    public static function ofOrder(
        Order $order,
        ?Invoice $invoice,
        array $creditNotes,
        ?Payment $latestPayment,
        ?string $repayDueOn,
        ?string $awaitingSettlementVia = null,
        ?BankTransferInstructionsData $bankTransfer = null,
        ?string $giroCodeSvg = null,
        ?OnSiteInstructionsData $onSite = null,
        bool $settlementOverdue = false,
        ?Payment $settledPayment = null,
        ?FulfillmentData $fulfillment = null,
        ?MyPickupData $pickup = null,
    ): self {
        // Spec §11: list price, one row per code, total. The order was read
        // through `MyOrderQuery` (owner = actor) before it got here.
        $discounts = app(LineDiscounts::class)->forOrder($order);
        $summary = MyOrderData::ofOrder($order, $invoice, $creditNotes, $discounts);

        return new self(
            id: $summary->id,
            placedAt: $summary->placedAt,
            settlesType: $summary->settlesType,
            settlesId: $summary->settlesId,
            settlesLabel: $summary->settlesLabel,
            status: $summary->status,
            currency: $summary->currency,
            totalNet: $order->total_net,
            totalTax: $order->total_tax,
            totalGross: $summary->totalGross,
            smallBusinessScheme: $order->tax_treatment === TaxTreatment::SmallBusiness,
            invoiceNumber: $summary->invoiceNumber,
            invoicePaid: $summary->invoicePaid,
            payUrl: $summary->payUrl,
            documentUrl: $summary->documentUrl,
            lines: $summary->lines,
            creditNotes: $summary->creditNotes,
            paymentStatus: $latestPayment?->status,
            paidAt: $order->paid_at?->toIso8601String(),
            billingParty: $summary->settledExternally === null ? $order->billing_party : null,
            repayDueOn: $repayDueOn,
            settledExternally: $summary->settledExternally,
            awaitingSettlementVia: $awaitingSettlementVia,
            bankTransfer: $bankTransfer,
            giroCodeSvg: $giroCodeSvg,
            onSite: $onSite,
            invoiceFollows: $bankTransfer !== null
                && ! $bankTransfer->purposeIsInvoiceNumber
                && $invoice === null,
            settlementOverdue: $settlementOverdue,
            subtotalGross: $discounts->isEmpty() ? null : bcadd((string) $order->total_gross, $discounts->totalGross(), 2),
            coupons: array_map(
                static fn (array $row): array => ['code' => $row['code'], 'discountGross' => $row['discountGross']],
                $discounts->perCode(),
            ),
            paymentProviderLabel: $settledPayment === null ? null : ProviderLabels::labelFor($settledPayment->provider),
            paymentMethodLabel: $settledPayment?->method?->label(),
            paymentReference: $settledPayment?->reference,
            fulfillment: $fulfillment,
            pickup: $pickup,
        );
    }
}
