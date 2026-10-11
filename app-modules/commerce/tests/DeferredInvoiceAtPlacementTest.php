<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Konventix\Commerce\Actions\AddBillingAddressToOrder;
use Konventix\Commerce\Actions\IssueInvoiceAtPlacement;
use Konventix\Commerce\Actions\MarkInvoicePaid;
use Konventix\Commerce\Data\AddOrderBillingAddressData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Documents\InvoiceDocumentRenderer;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\InvoiceIssued;
use Konventix\Commerce\Listeners\ConfirmDeferredSettlementOnOrderSettlementDeferred;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\SettlementAccount;

/**
 * ADR-0071 point 5, spec §5.1: choosing bank transfer issues the Rechnung
 * at placement — open, due on the order's own deadline, with the brand's
 * bank details snapshotted — so the payment reference can be the invoice
 * number. One per order (ADR-0048), whatever the payer does next; withheld
 * like any other while the §33 UStDV address is missing, and issued the
 * moment an operator adds it. Orders and starts come from the shared
 * `deferredInvoiceOrder()` / `deferredStart()` helpers.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
    Storage::fake('invoices');
    Mail::fake();
});

it('issues the open invoice at placement, due on the order\'s own deadline, with the bank details', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = deferredInvoiceOrder();

    deferredStart('bank_transfer', $account, $order);

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();

    expect($invoice->isPaid())->toBeFalse()
        ->and($invoice->due_on->toDateString())->toBe($order->fresh()->settlement_due_on->toDateString())
        ->and($invoice->due_on->toDateString())->toBe('2026-10-08')
        ->and($invoice->payee_account?->iban)->toBe('DE89370400440532013000')
        ->and($invoice->document_path)->not->toBeNull();
});

it('issues it for a cart order too', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder(settlesType: 'cart');

    deferredStart('bank_transfer', $account, $order);

    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('issues nothing for pay at the entrance', function (): void {
    paidInvoiceBrand();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder();

    deferredStart('on_site', $door, $order);

    expect(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();
});

it('keeps one invoice when the payer switches back and forth or reloads', function (): void {
    paidInvoiceBrand();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    $door = SettlementAccount::factory()->onSite()->create();
    $order = deferredInvoiceOrder();

    deferredStart('bank_transfer', $transfer, $order);
    deferredStart('bank_transfer', $transfer, $order->fresh());
    deferredStart('on_site', $door, $order->fresh());
    deferredStart('bank_transfer', $transfer, $order->fresh());

    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('withholds the invoice above the small-amount ceiling without a postal address, and issues it once the address is added', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = deferredInvoiceOrder('300.00');

    deferredStart('bank_transfer', $account, $order);

    expect(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();

    $this->travelTo(Carbon::parse('2026-09-30 10:00:00'));

    app(AddBillingAddressToOrder::class)->handle($order->fresh(), new AddOrderBillingAddressData(
        organizationName: null,
        recipientName: 'Erika Musterfrau',
        addressLine: 'Hauptstraße 1',
        postalCode: '10115',
        city: 'Berlin',
        countryCode: 'DE',
        vatId: null,
    ));

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();

    // The payer's deadline did not move because the address came later.
    expect($invoice->isPaid())->toBeFalse()
        ->and($invoice->due_on->toDateString())->toBe('2026-10-08')
        ->and($invoice->payee_account)->not->toBeNull();
});

it('announces the invoice once, through the ordinary InvoiceIssued', function (): void {
    paidInvoiceBrand();
    Event::fake([InvoiceIssued::class]);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder();

    deferredStart('bank_transfer', $account, $order);
    deferredStart('bank_transfer', $account, $order->fresh());

    Event::assertDispatchedTimes(InvoiceIssued::class, 1);
});

it('never reuses a paid invoice: a repayment by transfer after a reversal issues nothing', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder();
    $paid = Invoice::factory()->forOrder($order)->create(['paid_at' => now()->subDays(3)]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    deferredStart('bank_transfer', $account, $order);

    expect(app(IssueInvoiceAtPlacement::class)->handle($order->fresh()))->toBeNull()
        ->and(Invoice::query()->where('order_id', $order->id)->sole()->is($paid))->toBeTrue();
});

it('renders the GiroCode only on an open invoice that carries a payee account', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder();
    deferredStart('bank_transfer', $account, $order);

    $captured = null;
    View::composer('commerce::invoices.document', function (ViewContract $view) use (&$captured): void {
        $captured = $view;
    });

    // The page the renderer handed to dompdf, rendered again as HTML.
    $html = function (Invoice $invoice) use (&$captured): string {
        $captured = null;
        app(InvoiceDocumentRenderer::class)->render($invoice);

        expect($captured)->toBeInstanceOf(ViewContract::class);

        return $captured->render();
    };

    $open = Invoice::query()->where('order_id', $order->id)->sole();
    expect($html($open))->toContain('data:image/png');

    $paid = app(MarkInvoicePaid::class)->handle($open, new PaymentSnapshotData(
        paidAt: now()->toIso8601String(),
        provider: SettlementAccount::PROVIDER_BANK_TRANSFER,
        paymentReference: null,
    ));
    expect($html($paid->fresh()))->not->toContain('data:image/png');

    expect($html(Invoice::factory()->create()))->not->toContain('data:image/png');
});

it('issues nothing for an order that no longer awaits payment, whatever a stale pending row says', function (): void {
    paidInvoiceBrand();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $account);
    $order->forceFill(['status' => OrderStatus::Cancelled])->save();

    expect(app(IssueInvoiceAtPlacement::class)->handle($order->fresh()))->toBeNull()
        ->and(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();
});

it('retries the placement invoice from the queue: a failed first run issues nothing, the next run exactly one, a repeat none more', function (): void {
    paidInvoiceBrand();
    Queue::fake([CallQueuedListener::class]);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = deferredInvoiceOrder();

    deferredStart('bank_transfer', $account, $order);

    $queued = Queue::pushed(CallQueuedListener::class)
        ->filter(fn (CallQueuedListener $job): bool => $job->class === ConfirmDeferredSettlementOnOrderSettlementDeferred::class);

    expect($queued)->toHaveCount(1)
        ->and($queued->first()->tries)->toBe(5)
        ->and($queued->first()->afterCommit)->toBeTrue()
        ->and(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();

    $job = $queued->first()->setJob(Mockery::mock(QueueJob::class));
    $fail = true;
    Event::listen(InvoiceIssued::class, function () use (&$fail): void {
        if ($fail) {
            throw new RuntimeException('numbering hiccup');
        }
    });

    expect(fn () => $job->handle(app()))->toThrow(RuntimeException::class)
        ->and(Invoice::query()->where('order_id', $order->id)->exists())->toBeFalse();

    $fail = false;
    $job->handle(app());
    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1);

    $job->handle(app());
    expect(Invoice::query()->where('order_id', $order->id)->count())->toBe(1);
});
