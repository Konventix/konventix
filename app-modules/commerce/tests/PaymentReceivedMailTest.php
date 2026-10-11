<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;

/**
 * Spec §5.1, controller ruling A1: once an open invoice the payer already
 * holds is paid — the booked transfer, or a card or door payment after the
 * payer switched away from the transfer — the payer is told the money
 * arrived, how it was paid, and that that one Rechnung (ADR-0048) is now
 * paid. It is marked paid without a new document (ADR-0031), so no
 * `commerce.invoice-paid` goes out: its attachment would still read
 * "payable by". An order that never had an open invoice keeps today's
 * paid-invoice mail and gets no payment-received mail.
 *
 * `Queue::fake([SendQueuedMessage::class])` keeps the invoice document job
 * in-process (.ai/rules/tests.md), so today's invoice mails really run.
 */
function receivedMailPushed(string $templateKey): int
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey)
        ->count();
}

function receivedMailSole(): SendQueuedMessage
{
    return Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-received')
        ->sole();
}

/** A card payment through the shared webhook-side transition. */
function receivedMailCardPayment(Order $order): void
{
    // A helper defined in another *Test.php is invisible under
    // --parallel (.ai/rules/tests.md), so the row is built here.
    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'amount' => $order->total_gross,
        'currency' => $order->currency,
    ]);

    app(RecordPaymentSuccess::class)->handle($payment);
}

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
});

it('tells the payer the transfer arrived, marks the one invoice paid, and sends no invoice mail', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id, 'de');
    // `SendMessage` resolves the effective locale from `users.locale`
    // (ADR-0068 §5); the label must be spoken in that same locale.
    $payer->forceFill(['locale' => 'de'])->save();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $account, $order);
    $issuedMails = receivedMailPushed('commerce.invoice-issued');

    $this->travelTo(Carbon::parse('2026-10-02 09:00:00'));
    app(SettlementAdapterRegistry::class)->forProvider('bank_transfer')
        ->markOrderPaid($account->id, $order->fresh(), '119.00', 'EUR', 'bank_transfer');

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $received = receivedMailSole()->message;
    $payload = $received->payload->toArray();
    $body = app(TemplateRenderer::class)->render($received)->body;

    expect($invoice->isPaid())->toBeTrue()
        ->and($payload['orderNumberShort'])->toBe(SettlementInstructions::orderReference($order))
        ->and($payload['invoiceNumber'])->toBe($invoice->invoice_number)
        ->and($payload['amount'])->toBe('119.00')
        ->and($payload['currency'])->toBe('EUR')
        ->and($payload['receivedOn'])->toBe('02.10.2026')
        ->and($payload['paidVia'])->toBe('Überweisung (Vorkasse)')
        ->and($received->recipientId)->toBe($payer->id)
        ->and($received->recipientLocale)->toBe('de')
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(0)
        ->and(receivedMailPushed('commerce.invoice-issued'))->toBe($issuedMails)
        ->and($body)->toContain($invoice->invoice_number)
        ->and($body)->toContain('Überweisung (Vorkasse)');
});

it('tells the payer a card payment settled the open transfer invoice, naming the card method', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $account, $order);

    $this->travelTo(Carbon::parse('2026-09-30 18:30:00'));
    receivedMailCardPayment($order);

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $payload = receivedMailSole()->message->payload->toArray();

    expect($invoice->isPaid())->toBeTrue()
        ->and($invoice->paid_provider)->toBe('stripe')
        ->and($payload['invoiceNumber'])->toBe($invoice->invoice_number)
        ->and($payload['paidVia'])->toBe('Stripe')
        ->and($payload['receivedOn'])->toBe('30.09.2026')
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(0);
});

it('sends no payment-received mail for an order that never had an open invoice', function (string $provider): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $order = deferredInvoiceOrder(payer: $payer);

    $this->travelTo(Carbon::parse('2026-09-30 18:30:00'));

    if ($provider === 'on_site') {
        $door = SettlementAccount::factory()->onSite()->create();
        deferredStart('on_site', $door, $order);
        $this->travelTo(Carbon::parse('2026-10-03 16:00:00'));
        app(SettlementAdapterRegistry::class)->forProvider('on_site')
            ->markOrderPaid($door->id, $order->fresh(), '119.00', 'EUR', 'on_site');
    } else {
        receivedMailCardPayment($order);
    }

    // Today's behaviour: a new Rechnung issued paid, and its own mail.
    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->isPaid())->toBeTrue()
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(1)
        ->and(receivedMailPushed('commerce.payment-received'))->toBe(0);
})->with(['stripe', 'on_site']);

it('issues one paid invoice for a transfer booked without an open invoice, with its invoice-paid mail and no payment-received mail', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    // The pending row without a start: no placement invoice exists, so the
    // booking itself issues the Rechnung, already paid.
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);

    app(SettlementAdapterRegistry::class)->forProvider('bank_transfer')
        ->markOrderPaid($account->id, $order->fresh(), '119.00', 'EUR', 'bank_transfer');

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->isPaid())->toBeTrue()
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(1)
        ->and(receivedMailPushed('commerce.payment-received'))->toBe(0);
});

it('tells the payer the entrance payment settled the transfer invoice after a switch, with no invoice-paid mail', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    deferredStart('bank_transfer', $transfer, $order);
    deferredStart('on_site', $door, $order->fresh());

    $this->travelTo(Carbon::parse('2026-10-03 16:00:00'));
    app(SettlementAdapterRegistry::class)->forProvider('on_site')
        ->markOrderPaid($door->id, $order->fresh(), '119.00', 'EUR', 'on_site');

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();
    $payload = receivedMailSole()->message->payload->toArray();

    expect($invoice->isPaid())->toBeTrue()
        ->and($invoice->paid_provider)->toBe('on_site')
        ->and($payload['invoiceNumber'])->toBe($invoice->invoice_number)
        ->and($payload['receivedOn'])->toBe('03.10.2026')
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(0);
});

it('confirms a repayment by transfer with the order reference and no invoice number', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(payer: $payer);
    // Paid by an earlier transfer: same provider, so only its older
    // `paid_at` tells it apart from one this booking marked paid.
    Invoice::factory()->forOrder($order)->create(['paid_at' => now()->subDays(3), 'paid_provider' => 'bank_transfer']);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    deferredStart('bank_transfer', $account, $order->fresh());

    $this->travelTo(Carbon::parse('2026-10-02 09:00:00'));
    app(SettlementAdapterRegistry::class)->forProvider('bank_transfer')
        ->markOrderPaid($account->id, $order->fresh(), '119.00', 'EUR', 'bank_transfer');

    $received = receivedMailSole()->message;
    $payload = $received->payload->toArray();
    $body = app(TemplateRenderer::class)->render($received)->body;

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->paid_at->toDateString())->toBe('2026-09-25')
        ->and($payload['invoiceNumber'])->toBeNull()
        ->and($payload['orderNumberShort'])->toBe(SettlementInstructions::orderReference($order))
        ->and($body)->toContain(SettlementInstructions::orderReference($order))
        ->and($body)->not->toContain('Rechnung')
        ->and($body)->not->toContain('invoice')
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(0);
});

it('confirms a booked transfer whose invoice is withheld for a missing address, with no invoice number', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    // Over the small-amount ceiling with no postal address (#4): no
    // Rechnung at placement, and none at payment either.
    $order = deferredInvoiceOrder('300.00', $payer);
    deferredStart('bank_transfer', $account, $order);
    expect(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();

    $this->travelTo(Carbon::parse('2026-10-02 09:00:00'));
    app(SettlementAdapterRegistry::class)->forProvider('bank_transfer')
        ->markOrderPaid($account->id, $order->fresh(), '300.00', 'EUR', 'bank_transfer');

    $payload = receivedMailSole()->message->payload->toArray();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse()
        ->and($payload['invoiceNumber'])->toBeNull()
        ->and($payload['amount'])->toBe('300.00')
        ->and($payload['orderNumberShort'])->toBe(SettlementInstructions::orderReference($order))
        ->and(receivedMailPushed('commerce.invoice-paid'))->toBe(0);
});

it('sends no payment-received mail for a free order, even when its invoice was created a second before it was marked paid', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $order = deferredInvoiceOrder(payer: $payer);
    $paidAt = now();
    // The €0 path creates the invoice and marks it paid in one transaction; both
    // columns are whole seconds, so a second boundary between the two writes makes
    // `created_at < paid_at` hold.
    Invoice::factory()->forOrder($order)->create([
        'paid_at' => $paidAt,
        'paid_provider' => 'none',
        'created_at' => $paidAt->copy()->subSecond(),
    ]);

    event(new OrderPaid(
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: 'registration',
        settlesId: $order->settles_id,
        amountPaid: '0.00',
        currency: 'EUR',
        paidAt: $paidAt->toIso8601String(),
        settlementMethod: SettlementAccount::PROVIDER_NONE,
    ));

    expect(receivedMailPushed('commerce.payment-received'))->toBe(0);
});
