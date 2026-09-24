<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Actions\RecordOwnRefund;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Listeners\IssueInvoiceOnOrderPaid;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\InvoiceNumberRange;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Identity\Models\User;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * #295: an order copied by hand from Eventula is a paid sale settled
 * outside this instance (ADR-0058). It must never draw a GoBD invoice
 * number (ADR-0031: the series is gapless and begins with the first
 * Konventix sale), by any path.
 */

/**
 * A paid legacy order *with* a billing party and one line, under the
 * small-amount ceiling — so every other guard in `IssueInvoiceOnOrderPaid`
 * would let it through, and only the legacy marker can stop it.
 */
function legacyOrderWithBillingParty(): Order
{
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create([
        'settles_type' => 'cart',
        'total_net' => '100.00',
        'total_tax' => '19.00',
        'total_gross' => '119.00',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example'),
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'label' => 'LAN-Ticket',
        'unit_amount_net' => '100.00',
        'tax_rate' => '19.00',
        'line_net' => '100.00',
        'line_tax' => '19.00',
        'line_gross' => '119.00',
    ]);

    // Re-read so the DB defaults (tax_treatment, price_display) are set,
    // as IssueInvoice would see a real row.
    return $order->fresh();
}

it('marks a legacy order through the factory state and isLegacy()', function (): void {
    paidInvoiceBrand();

    $legacy = Order::factory()->legacy('eventula', 'purchase:4711')->create()->fresh();
    $ordinary = Order::factory()->paid()->create()->fresh();

    expect($legacy->isLegacy())->toBeTrue()
        ->and($legacy->legacy_source)->toBe('eventula')
        ->and($legacy->legacy_reference)->toBe('purchase:4711')
        ->and($legacy->status->value)->toBe('paid')
        ->and($legacy->paid_at?->isPast())->toBeTrue()
        ->and($ordinary->isLegacy())->toBeFalse()
        ->and($ordinary->legacy_source)->toBeNull()
        ->and($ordinary->legacy_reference)->toBeNull();
});

it('issues no invoice and draws no number when OrderPaid is replayed for a legacy order', function (): void {
    $brand = paidInvoiceBrand();
    $order = legacyOrderWithBillingParty();
    Log::spy();

    app(IssueInvoiceOnOrderPaid::class)->handle(new OrderPaid(
        orderId: $order->id,
        brandId: $brand->id,
        settlesType: $order->settles_type,
        settlesId: $order->settles_id,
        amountPaid: $order->total_gross,
        currency: $order->currency,
        paidAt: now()->toIso8601String(),
        settlementMethod: 'stripe',
    ));

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceNumberRange::query()->count())->toBe(0);

    Log::shouldHaveReceived('info')
        ->with('Order settled outside this instance; no invoice is issued.', [
            'order_id' => $order->id,
            'brand_id' => $brand->id,
            'legacy_source' => 'eventula',
        ])
        ->once();
});

it('refuses a direct IssueInvoice call for a legacy order without drawing a number', function (): void {
    $brand = paidInvoiceBrand();
    $order = legacyOrderWithBillingParty();
    $seller = app(OperatorSettings::class)->sellerForBrand($brand->id);

    expect(fn () => app(IssueInvoice::class)->handle(
        $order,
        $order->billing_party,
        $seller,
        termsDays: 0,
        paid: new PaymentSnapshotData(
            paidAt: now()->toIso8601String(),
            provider: 'stripe',
            paymentReference: null,
        ),
    ))->toThrow(RuntimeException::class, "Order [{$order->id}] was settled outside this instance (eventula); no invoice may be issued for it.");

    expect(Invoice::query()->count())->toBe(0)
        ->and(InvoiceNumberRange::query()->count())->toBe(0);
});

/**
 * #295 acceptance 4/5: no money action on a legacy order. The money was
 * taken by Eventula, so there is no payment at a provider this instance
 * could send back and nothing left to book — every refusal happens in the
 * Action, and the console turns it into a 422 without touching the order.
 */
it('422s a console refund of a legacy order and leaves it paid', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders', 'commerce.issue-refunds']);

    // Created before the request: the admin host resolves no brand
    // (tests.md), and read back below with withoutBrandScope().
    $this->withBrand();
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create();
    Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'external_id' => null,
        'provider_transaction_id' => 'pi_eventula_1',
        'settlement_account_id' => null,
        'amount' => (string) $order->total_gross,
        'currency' => $order->currency,
    ]);

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/refund", [
            'reasonCode' => 'customer-request',
        ])
        ->assertStatus(422)
        ->assertInvalid(['order' => 'settled outside']);

    expect(Order::withoutBrandScope()->findOrFail($order->id)->status)->toBe(OrderStatus::Paid)
        ->and(CreditNote::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0)
        ->and(PaymentReversal::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0);
});

it('refuses RecordOwnRefund for a legacy order', function (): void {
    $this->withBrand();
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create();
    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'external_id' => null,
        'provider_transaction_id' => 'pi_eventula_1',
        'settlement_account_id' => null,
        'amount' => (string) $order->total_gross,
        'currency' => $order->currency,
    ]);

    expect(fn () => app(RecordOwnRefund::class)->handle($order, $payment, (string) $order->total_gross, 're_test_legacy'))
        ->toThrow(RuntimeException::class, "Order [{$order->id}] was settled outside this instance (eventula); there is no payment at a provider to refund.");

    expect(PaymentReversal::query()->count())->toBe(0);
});

it('422s booking a manual payment on a legacy order', function (): void {
    [, $admin] = commerceOperator();

    $this->withBrand();
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create();
    $paidAt = $order->fresh()->paid_at?->toIso8601String();

    Event::fake([OrderPaid::class]);

    // The legacy reason, not "not pending": the order *is* paid, and the
    // operator should read why nothing can be booked against it.
    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/payment")
        ->assertStatus(422)
        ->assertInvalid(['order' => 'settled outside this instance (eventula); nothing can be booked against it']);

    $after = Order::withoutBrandScope()->findOrFail($order->id);

    expect($after->status)->toBe(OrderStatus::Paid)
        ->and($after->paid_at?->toIso8601String())->toBe($paidAt)
        ->and(Payment::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0);

    Event::assertNotDispatched(OrderPaid::class);
});

it('shows the legacy marker on the console order page', function (): void {
    [, $admin] = commerceOperator();

    $this->withBrand();
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create();
    $ordinary = Order::factory()->paid()->create();

    $this->actingAs($admin)
        ->get("http://admin.commerce.test/admin/orders/{$order->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/orders/Show')
            ->where('order.legacy.source', 'eventula')
            ->where('order.legacy.reference', 'purchase:4711'));

    $this->actingAs($admin)
        ->get("http://admin.commerce.test/admin/orders/{$ordinary->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('order.legacy', null));

    $response = $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders')
        ->assertOk();

    $rows = collect($response->viewData('page')['props']['orders']['data']);

    expect($rows->firstWhere('id', $order->id)['legacySource'])->toBe('eventula')
        ->and($rows->firstWhere('id', $ordinary->id)['legacySource'])->toBeNull();
});

/**
 * #295 acceptance 6: the sweeps leave a legacy order and its payment alone.
 * The payment is the shape the runbook's step 3 writes: succeeded, the
 * Eventula transaction id, no hosted session and no settlement account —
 * received yesterday, so it sits inside the Stripe settled pass's window.
 */
it('leaves a legacy payment out of both reconciliation passes', function (): void {
    $this->withBrand();
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create();
    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'external_id' => null,
        'provider_transaction_id' => 'pi_eventula_1',
        'settlement_account_id' => null,
        'amount' => (string) $order->total_gross,
        'currency' => $order->currency,
        'received_at' => now()->subDay(),
    ]);

    $stripe = new ReconciliationTestStripeApi;
    app()->instance(StripeApi::class, $stripe);

    $this->artisan('commerce:reconcile-payments', ['--settled' => true])->assertSuccessful();
    $this->artisan('commerce:reconcile-payments', ['--pending' => true])->assertSuccessful();

    expect($stripe->reversalFetches)->toBe([])
        ->and($stripe->sessionFetches)->toBe([])
        ->and($payment->refresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($order->refresh()->status)->toBe(OrderStatus::Paid);
});

it('leaves a paid legacy registration order to itself when the expiry sweep runs', function (): void {
    $this->withBrand();
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create([
        'settles_type' => 'registration',
        'settles_id' => (string) Str::ulid(),
    ]);
    // Two days old: far past the payment window the sweep measures.
    $order->forceFill(['created_at' => now()->subDays(2)])->save();

    Event::fake([OrderCancelled::class]);

    $this->artisan('commerce:expire-registration-orders')->assertSuccessful();

    expect($order->refresh()->status)->toBe(OrderStatus::Paid);
    Event::assertNotDispatched(OrderCancelled::class);
});

it('shows a legacy order to its payer as paid via Eventula, with amount and lines but no invoice or pay link', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $order = legacyOrderWithBillingParty();
    $order->forceFill(['payer_user_id' => $me->getKey()])->save();

    // The factory's `legacy()` state sets paid_at one year back; the page
    // gets that instant as ISO 8601, the way every other instant travels
    // (js.md), so the expected value is the row's own paid_at rendered so.
    $settledAt = $order->fresh()->paid_at?->toIso8601String();

    $this->actingAs($me)
        ->get('/my/orders')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Index')
            ->has('orders', 1)
            ->where('orders.0.settledExternally.source', 'eventula')
            ->where('orders.0.settledExternally.settledAt', $settledAt)
            ->where('orders.0.invoiceNumber', null)
            ->where('orders.0.invoicePaid', false)
            ->where('orders.0.documentUrl', null)
            ->where('orders.0.payUrl', null)
            // 100.00 net + 19 % = 119.00 gross, as legacyOrderWithBillingParty() wrote it.
            ->where('orders.0.totalGross', '119.00')
            ->where('orders.0.lines.0.label', 'LAN-Ticket'));
});

it('carries the same marker on the order detail page', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $order = legacyOrderWithBillingParty();
    $order->forceFill(['payer_user_id' => $me->getKey()])->save();

    $this->actingAs($me)
        ->get('/my/orders/'.$order->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('commerce/my/Show')
            ->where('order.settledExternally.source', 'eventula')
            ->where('order.settledExternally.settledAt', $order->fresh()->paid_at?->toIso8601String())
            ->where('order.invoiceNumber', null)
            ->where('order.documentUrl', null)
            ->where('order.payUrl', null));
});

it('never offers a document for a legacy order even when an invoice row exists beside it', function (): void {
    $this->withBrand();
    Storage::fake('invoices');
    Storage::disk('invoices')->put('archive/legacy.pdf', '%PDF-1.4 sealed');
    $me = User::factory()->create();
    $order = legacyOrderWithBillingParty();
    $order->forceFill(['payer_user_id' => $me->getKey()])->save();

    // Defensive: the guards of Task 1 keep this row from ever being written;
    // if one is there anyway, the payer is still not handed it.
    Invoice::factory()->create([
        'order_id' => $order->getKey(),
        'invoice_number' => 'KVX-2026-00042',
        'document_path' => 'archive/legacy.pdf',
        'document_disk' => 'invoices',
    ]);

    $this->actingAs($me)
        ->get('/my/orders')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('orders.0.settledExternally.source', 'eventula')
            ->where('orders.0.invoiceNumber', null)
            ->where('orders.0.invoicePaid', false)
            ->where('orders.0.documentUrl', null));
});
