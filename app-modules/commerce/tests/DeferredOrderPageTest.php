<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\SettlementAdapterRegistry;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Jobs\SendQueuedMessage;

/**
 * Spec §5.1/§5.2: after `start`, the payer lands on their order
 * (`commerce.mine.show`) and it says how to pay — for a transfer the
 * account, amount, deadline, reference and a GiroCode; at the entrance the
 * amount, the desk reference and the brand's note, with no invoice and no
 * ticket before the payment is booked. The page props carry the two
 * instruction Data objects, never the settlement row.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
    Storage::fake('invoices');
    Queue::fake([SendQueuedMessage::class]);
});

it('shows a bank transfer payer the account, amount, deadline, invoice-number reference and GiroCode', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = deferredInvoiceOrder('119.00', $payer);
    deferredStart('bank_transfer', $account, $order);
    $invoice = Invoice::query()->where('order_id', $order->id)->sole();

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) use ($invoice): void {
            $page->component('commerce/my/Show')
                ->where('order.awaitingSettlementVia', 'bank_transfer')
                ->where('order.bankTransfer.accountHolder', 'SXLAN e.V.')
                ->where('order.bankTransfer.ibanGrouped', 'DE89 3704 0044 0532 0130 00')
                ->where('order.bankTransfer.iban', 'DE89370400440532013000')
                ->where('order.bankTransfer.bic', 'COBADEFFXXX')
                ->where('order.bankTransfer.amount', '119.00')
                ->where('order.bankTransfer.dueOn', '2026-10-08')
                ->where('order.bankTransfer.purpose', $invoice->invoice_number)
                ->where('order.bankTransfer.purposeIsInvoiceNumber', true)
                ->where('order.invoiceFollows', false)
                ->where('order.settlementOverdue', false)
                ->where('order.onSite', null)
                ->where('order.invoiceNumber', $invoice->invoice_number)
                ->where('order.invoicePaid', false)
                ->missing('order.settlementAccount')
                ->missing('order.payment');

            expect($page->toArray()['props']['order']['giroCodeSvg'])->toStartWith('<svg');
        });
});

it('falls back to the order reference while the invoice waits for an address, and says the invoice follows', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder('300.00', $payer);
    deferredStart('bank_transfer', $account, $order);

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.bankTransfer.purpose', SettlementInstructions::orderReference($order))
            ->where('order.bankTransfer.purposeIsInvoiceNumber', false)
            ->where('order.invoiceFollows', true)
            ->where('order.invoiceNumber', null));
});

it('never says an invoice follows when the order already holds a paid invoice (a reversed order repaid by transfer)', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder('119.00', $payer);
    $adapter = app(SettlementAdapterRegistry::class)->forProvider('bank_transfer');
    $adapter->startSettlement($account, $order);
    $adapter->markOrderPaid($account->id, $order->fresh(), '119.00', 'EUR', 'bank_transfer');

    // ADR-0057: the booked transfer bounces; the payer repays by transfer.
    $order->refresh()->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => 'bank_transfer',
        'status' => PaymentStatus::Pending,
        'amount' => '119.00',
        'currency' => 'EUR',
        'settlement_account_id' => $account->id,
    ]);

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.awaitingSettlementVia', 'bank_transfer')
            ->where('order.bankTransfer.purposeIsInvoiceNumber', false)
            ->where('order.invoicePaid', true)
            ->where('order.invoiceFollows', false));
});

it('marks a transfer overdue only once its due day has passed in the brand\'s own calendar', function (): void {
    $brand = paidInvoiceBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = deferredInvoiceOrder('119.00', $payer);
    deferredStart('bank_transfer', $account, $order);

    expect($order->fresh()->settlement_due_on->toDateString())->toBe('2026-10-08');

    // 21:30 UTC on the due day is 23:30 in Berlin: still the due day.
    $this->travelTo(Carbon::parse('2026-10-08 21:30:00', 'UTC'));
    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.settlementOverdue', false));

    // 22:30 UTC is 00:30 on the 9th in Berlin — overdue, though still the
    // 8th in UTC. Display-only: the instructions stay on the page.
    $this->travelTo(Carbon::parse('2026-10-08 22:30:00', 'UTC'));
    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.settlementOverdue', true)
            ->where('order.awaitingSettlementVia', 'bank_transfer')
            ->where('order.bankTransfer.dueOn', '2026-10-08')
            ->where('order.status', 'pending'));
});

it('shows the transfer text block without a GiroCode for a non-euro order', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder('119.00', $payer);
    $order->forceFill(['currency' => 'CHF'])->save();
    deferredStart('bank_transfer', $account, $order->fresh());

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.awaitingSettlementVia', 'bank_transfer')
            ->where('order.bankTransfer.currency', 'CHF')
            ->where('order.bankTransfer.amount', '119.00')
            ->where('order.bankTransfer.iban', 'DE89370400440532013000')
            ->where('order.giroCodeSvg', null));
});

it('shows an on-site payer the amount, the desk reference and the note, and no invoice', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $door = SettlementAccount::factory()->onSite('Kasse im Foyer, ab 16 Uhr.')->create();
    $order = deferredInvoiceOrder('119.00', $payer);
    deferredStart('on_site', $door, $order);

    $this->actingAs($payer)
        ->get('/my/orders/'.$order->id)
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.awaitingSettlementVia', 'on_site')
            ->where('order.onSite.amount', '119.00')
            ->where('order.onSite.reference', SettlementInstructions::orderReference($order))
            ->where('order.onSite.instructions', 'Kasse im Foyer, ab 16 Uhr.')
            ->where('order.bankTransfer', null)
            ->where('order.giroCodeSvg', null)
            ->where('order.invoiceFollows', false)
            ->where('order.settlementOverdue', false)
            ->where('order.invoiceNumber', null)
            ->where('order.documentUrl', null));
});

it('shows neither block for a hosted attempt or once the transfer is booked', function (): void {
    $brand = paidInvoiceBrand();
    $payer = orderMailsRecipient($brand->id);
    $hosted = deferredInvoiceOrder('119.00', $payer);
    Payment::factory()->create(['order_id' => $hosted->id, 'provider' => 'stripe', 'amount' => '119.00']);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $booked = deferredInvoiceOrder('119.00', $payer);
    $adapter = app(SettlementAdapterRegistry::class)->forProvider('bank_transfer');
    $adapter->startSettlement($account, $booked);
    $adapter->markOrderPaid($account->id, $booked->fresh(), '119.00', 'EUR', 'bank_transfer');

    foreach ([$hosted, $booked] as $order) {
        $this->actingAs($payer)
            ->get('/my/orders/'.$order->id)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.awaitingSettlementVia', null)
                ->where('order.bankTransfer', null)
                ->where('order.giroCodeSvg', null)
                ->where('order.onSite', null)
                ->where('order.invoiceFollows', false)
                ->where('order.settlementOverdue', false));
    }
});
