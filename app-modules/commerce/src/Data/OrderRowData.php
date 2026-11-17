<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's orders list (#359, #295, ADR-0057). Dates are ISO
 * instants, formatted in the reader's own zone by `formatDateTime()` (#208,
 * #238), except the two calendar days (`settlementDueOn`, `brandToday`).
 * `daysOverdue` is whole days past the due day in the brand's own calendar,
 * 0 when not overdue and outside the awaiting-settlement view.
 */
#[TypeScript]
final class OrderRowData extends Data
{
    /**
     * @param  list<OrderReversalData>  $reversals
     */
    public function __construct(
        public readonly string $id,
        /** The short order reference the payer says at the desk (#359). */
        public readonly string $reference,
        /** Who owes the order; the billing party's name when no account is known. */
        public readonly ?string $payerName,
        public readonly ?string $payerUsername,
        /** The pending deferred payment's provider (awaiting-settlement view only). */
        public readonly ?string $pendingProvider,
        public readonly ?string $pendingProviderLabel,
        public readonly ?string $settlementDueOn,
        /** When the payer was last reminded (ISO instant). */
        public readonly ?string $remindedAt,
        public readonly int $daysOverdue,
        public readonly string $settlesType,
        public readonly string $settlesId,
        public readonly ?string $eventId,
        public readonly string $status,
        public readonly string $currency,
        public readonly string $totalNet,
        public readonly string $totalGross,
        public readonly string $taxTreatment,
        public readonly ?string $provider,
        public readonly ?string $providerLabel,
        /** #359: the booked method (cash, card terminal, ...); never taken from an unapplied row on a cancelled order. */
        public readonly ?string $method,
        public readonly ?string $methodLabel,
        public readonly array $reversals,
        public readonly ?UnappliedPaymentData $unappliedPayment,
        public readonly ?string $paidAt,
        public readonly ?string $createdAt,
        /** #295: the predecessor system a hand-copied sale was paid in; null for every order this instance sold. */
        public readonly ?string $legacySource,
        /** Today in the brand's own calendar, the booking dialog's default day (#359). */
        public readonly string $brandToday,
        public readonly ?OrderRowInvoiceData $invoice,
    ) {}

    /**
     * `of*`, never `from*` (.ai/rules/data.md).
     *
     * @param  Collection<int, PaymentReversal>  $reversals  the order's open reversals, newest first
     */
    public static function ofOrder(
        Order $order,
        ?Invoice $invoice,
        ?Payment $unapplied,
        Collection $reversals,
        ?string $provider,
        ?PaymentMethod $method,
        string $today,
        ?string $pendingProvider,
        ?string $payerName,
        ?string $payerUsername = null,
    ): self {
        $dueOn = $order->settlement_due_on?->toDateString();

        return new self(
            id: (string) $order->getKey(),
            reference: SettlementInstructions::orderReference($order),
            payerName: $payerName,
            payerUsername: $payerUsername,
            pendingProvider: $pendingProvider,
            pendingProviderLabel: $pendingProvider === null ? null : ProviderLabels::labelFor($pendingProvider),
            settlementDueOn: $dueOn,
            remindedAt: $order->settlement_reminded_at?->toIso8601String(),
            daysOverdue: $pendingProvider === null || $dueOn === null || $dueOn >= $today
                ? 0
                : (int) Carbon::parse($dueOn)->diffInDays(Carbon::parse($today)),
            settlesType: $order->settles_type,
            settlesId: $order->settles_id,
            eventId: $order->event_id,
            status: $order->status->value,
            currency: $order->currency,
            totalNet: $order->total_net,
            totalGross: $order->total_gross,
            taxTreatment: $order->tax_treatment->value,
            provider: $provider,
            providerLabel: $provider === null ? null : ProviderLabels::labelFor($provider),
            method: $method?->value,
            methodLabel: $method?->label(),
            reversals: array_values($reversals
                ->map(static fn (PaymentReversal $reversal): OrderReversalData => OrderReversalData::ofReversal($reversal))
                ->all()),
            unappliedPayment: $unapplied === null ? null : UnappliedPaymentData::ofPayment($unapplied),
            paidAt: $order->paid_at?->toIso8601String(),
            createdAt: $order->created_at?->toIso8601String(),
            legacySource: $order->legacy_source,
            brandToday: $today,
            invoice: $invoice === null ? null : new OrderRowInvoiceData(
                id: (string) $invoice->getKey(),
                number: $invoice->invoice_number,
                dueOn: $invoice->due_on->toDateString(),
                documentReady: $invoice->document_path !== null,
            ),
        );
    }
}
