<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Actions\MarkInvoicePaid;
use Konventix\Commerce\Actions\RaiseDunningLevel;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Documents\InvoiceWithholding;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\ProviderLabels;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * Spec 2026-09-24 §4.3: an invoice issued open (at placement for a bank
 * transfer, ADR-0071 point 5, or for an `invoice`-settled order) is marked
 * paid when the order is paid — the payment snapshot is written once, the
 * archived document is not re-rendered (ADR-0031), no second invoice is
 * issued (ADR-0048). And an open Vorkasse invoice is never dunned: overdue
 * is a display state (ADR-0071 point 7).
 */
function markedPaidOpenInvoice(Order $order): Invoice
{
    return app(IssueInvoice::class)->handle(
        $order,
        $order->billing_party,
        app(OperatorSettings::class)->sellerForBrand($order->brand_id),
        termsDays: 7,
    );
}

function markedPaidOrder(string $gross = '119.00', ?BillingPartyData $party = null): Order
{
    return Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => $gross,
        'billing_party' => $party ?? BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ])->fresh();
}

it('names why an invoice cannot be issued yet, one reason at a time', function (): void {
    $this->withBrand();
    $guard = app(InvoiceWithholding::class);

    expect($guard->reasonFor(Order::factory()->legacy()->create()))->toBe(InvoiceWithholding::LEGACY)
        ->and($guard->reasonFor(Order::factory()->create(['billing_party' => null])))->toBe(InvoiceWithholding::NO_BILLING_PARTY)
        ->and($guard->reasonFor(markedPaidOrder('300.00')))->toBe(InvoiceWithholding::POSTAL_ADDRESS_REQUIRED)
        ->and($guard->reasonFor(markedPaidOrder('300.00', BillingPartyData::ofAccount('Erika', 'e@x.example', 'Hauptstraße 1', '10115', 'Berlin', 'DE'))))->toBeNull()
        ->and($guard->reasonFor(markedPaidOrder('119.00')))->toBeNull();
});

it('marks the placement invoice of a booked bank transfer paid, once, without re-rendering it', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = markedPaidOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $invoice = markedPaidOpenInvoice($order)->fresh();
    $sealed = $invoice->document_sha256;

    app(SettlementAdapterRegistry::class)->forProvider('bank_transfer')
        ->markOrderPaid($account->id, $order, '119.00', 'EUR', 'bank_transfer');

    $invoices = Invoice::query()->where('order_id', $order->id)->get();
    $marked = $invoices->sole()->fresh();

    expect($invoices)->toHaveCount(1)
        ->and($marked->id)->toBe($invoice->id)
        ->and($marked->isPaid())->toBeTrue()
        ->and($marked->paid_provider)->toBe('bank_transfer')
        // In the invoice's own frozen locale, as IssueInvoice translates it.
        ->and($marked->paid_via)->toBe(app(Locales::class)->within($marked->locale, fn (): string => ProviderLabels::labelFor('bank_transfer')))
        ->and($marked->document_sha256)->toBe($sealed)
        ->and($marked->due_on->toDateString())->toBe($invoice->due_on->toDateString());
});

it('writes the payment snapshot exactly once', function (): void {
    paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();
    $invoice = markedPaidOpenInvoice(markedPaidOrder());

    $first = app(MarkInvoicePaid::class)->handle($invoice, new PaymentSnapshotData(
        paidAt: '2026-10-01T09:00:00+00:00',
        provider: 'bank_transfer',
        paymentReference: null,
    ));
    $second = app(MarkInvoicePaid::class)->handle($invoice->fresh(), new PaymentSnapshotData(
        paidAt: '2026-10-02T09:00:00+00:00',
        provider: 'stripe',
        paymentReference: 'pi_2',
    ));

    expect($second->paid_at?->toIso8601String())->toBe($first->paid_at?->toIso8601String())
        ->and($second->paid_provider)->toBe('bank_transfer');
});

it('keeps an awaiting bank transfer invoice out of the dunning ladder, and lets it in once nothing awaits', function (): void {
    $brand = paidInvoiceBrand();
    Storage::fake('invoices');
    Mail::fake();
    $this->travelTo(Carbon::parse('2026-09-01 10:00:00'));
    $order = markedPaidOrder();
    $payment = deferredPendingPayment($order);
    $invoice = markedPaidOpenInvoice($order);

    $this->travelTo(Carbon::parse('2026-10-20 10:00:00'));

    expect(app(RaiseDunningLevel::class)->handle($brand->id))->toBe(['overdue' => 0, 'raised' => 0])
        ->and($invoice->fresh()->overdue_at)->toBeNull();

    // The payer's transfer row expired (they switched and abandoned): an
    // open receivable like any other now.
    $payment->forceFill(['status' => PaymentStatus::Expired])->save();

    expect(app(RaiseDunningLevel::class)->handle($brand->id)['overdue'])->toBe(1);
});
