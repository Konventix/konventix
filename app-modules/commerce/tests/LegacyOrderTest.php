<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\IssueInvoice;
use Konventix\Commerce\Actions\RecordOwnRefund;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Data\PaymentSnapshotData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Commerce\Listeners\IssueInvoiceOnOrderPaid;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\InvoiceNumberRange;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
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
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/payment", commerceBookingPayload($order))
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

    // The control: an ordinary Stripe sale inside the same window, with a
    // settlement account and a hosted session. The settled pass must ask
    // about exactly this one — which proves the legacy filter is selective
    // rather than the pass never running at all.
    $account = SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_STRIPE]);
    $ordinaryOrder = Order::factory()->paid()->create(['total_gross' => '119.00', 'currency' => 'EUR']);
    Payment::factory()->succeeded()->create([
        'order_id' => $ordinaryOrder->id,
        'settlement_account_id' => $account->id,
        'provider' => 'stripe',
        'external_id' => 'cs_ordinary_1',
        'provider_transaction_id' => 'pi_ordinary_1',
        'amount' => '119.00',
        'currency' => 'EUR',
        'received_at' => now()->subDay(),
    ]);

    $stripe = new ReconciliationTestStripeApi;
    app()->instance(StripeApi::class, $stripe);

    $this->artisan('commerce:reconcile-payments', ['--settled' => true])->assertSuccessful();
    $this->artisan('commerce:reconcile-payments', ['--pending' => true])->assertSuccessful();

    expect($stripe->reversalFetches)->toBe(['pi_ordinary_1'])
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
            // The fixture carries a billing party; the page must not print
            // a "Rechnungsadresse" card for a sale nobody invoiced here.
            ->where('order.billingParty', null)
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

/**
 * #295 final review, Critical 1: Eventula charged on the operator's own
 * Stripe account (ADR-0058), the same account this instance's webhook
 * endpoint listens to. A dashboard refund or a dispute on an old Eventula
 * payment intent therefore arrives here, names the `provider_transaction_id`
 * the runbook wrote, and must move nothing: no reversal row, no status
 * change, no refund or reversal event — only a log line and an operations
 * notice, and a 200 so Stripe stops retrying.
 */
const LEGACY_ORDER_STRIPE_SECRET = 'whsec_legacy_order_test';

/**
 * @param  array<string, mixed>  $object
 */
function legacyOrderStripePost(string $type, string $objectName, array $object): TestResponse
{
    $payload = json_encode([
        'id' => 'evt_legacy_1',
        'object' => 'event',
        'type' => $type,
        'created' => Carbon::parse('2026-09-07 09:00:00')->getTimestamp(),
        'data' => ['object' => ['object' => $objectName, ...$object]],
    ], JSON_THROW_ON_ERROR);

    $timestamp = time();

    return test()->call(
        'POST',
        '/api/commerce/webhooks/stripe',
        server: [
            'HTTP_STRIPE_SIGNATURE' => sprintf(
                't=%d,v1=%s',
                $timestamp,
                hash_hmac('sha256', $timestamp.'.'.$payload, LEGACY_ORDER_STRIPE_SECRET),
            ),
            'CONTENT_TYPE' => 'application/json',
        ],
        content: $payload,
    );
}

/**
 * A console user holding `commerce.manage-products` in the brand — the
 * audience every `commerce.operations` notice went to before 0.37.0 — and
 * the operator's console admin, with the recipient rows Messaging projects
 * from `UserRegistered`. Returns the admin: the notice is a chain since #649
 * AP5, whose stage 1 is the admins (D-NTF-06).
 */
function legacyOrderOperationsHolder(string $brandId): User
{
    PermissionModel::query()->firstOrCreate(['name' => 'commerce.manage-products', 'guard_name' => 'web']);

    $role = Role::query()->create(['name' => 'Legacy Reversal Manager', 'guard_name' => 'web', 'brand_id' => $brandId]);
    $role->givePermissionTo(['commerce.manage-products']);

    $user = User::factory()->create();

    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return commerceNoticeAdmin($brandId);
}

/**
 * The runbook's step 3 shape: a paid legacy order and its one succeeded
 * Stripe payment carrying the Eventula payment intent, no hosted session,
 * no settlement account.
 *
 * @return array{0: Order, 1: Payment}
 */
function legacyOrderWithStripePayment(): array
{
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create([
        'settles_type' => 'cart',
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => 'stripe',
        'external_id' => null,
        'provider_transaction_id' => 'pi_eventula_1',
        'settlement_account_id' => null,
        'amount' => '119.00',
        'currency' => 'EUR',
        'received_at' => now()->subYear(),
    ]);

    return [$order, $payment];
}

function legacyOrderAssertNoticeRaised(User $holder, Order $order): void
{
    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job) use ($holder, $order): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.operations-notice'
            && $job->message->topicKey === 'commerce.operations'
            && $job->message->recipientId === $holder->id
            && $payload['kind'] === 'legacy-payment-reversal'
            && str_ends_with($payload['url'], '/admin/orders/'.$order->id);
    });

    $notice = commerceRaisedNotices('commerce.legacy-payment-reversal')->sole();

    expect(commerceNoticeRecipients())->toBe([$holder->id])
        ->and($notice->subject_type)->toBe('commerce.payment')
        ->and($notice->dedupe_key)->toStartWith('legacy-payment-reversal:'.$notice->subject_id.':');
}

it('logs a Stripe dashboard refund on an Eventula sale and hands it to operations without moving the order', function (): void {
    $brand = $this->withBrand();
    config(['services.stripe.webhook_secret' => LEGACY_ORDER_STRIPE_SECRET]);
    $holder = legacyOrderOperationsHolder($brand->id);
    [$order, $payment] = legacyOrderWithStripePayment();

    Queue::fake();
    Log::spy();
    Event::fake([OrderRefunded::class, PaymentReversed::class]);

    legacyOrderStripePost('charge.refunded', 'charge', [
        'id' => 'ch_eventula_1',
        'payment_intent' => 'pi_eventula_1',
        'amount' => 11900,
        'amount_refunded' => 11900,
        'currency' => 'eur',
        'created' => Carbon::parse('2026-09-07 09:00:00')->getTimestamp(),
        'refunds' => ['object' => 'list', 'data' => [['id' => 're_eventula_1', 'reason' => 'requested_by_customer']]],
    ])->assertOk();

    expect(Order::withoutBrandScope()->findOrFail($order->id)->status)->toBe(OrderStatus::Paid)
        ->and(Payment::withoutBrandScope()->findOrFail($payment->id)->status)->toBe(PaymentStatus::Succeeded)
        ->and(PaymentReversal::withoutBrandScope()->count())->toBe(0)
        ->and(CreditNote::withoutBrandScope()->count())->toBe(0);

    Event::assertNotDispatched(OrderRefunded::class);
    Event::assertNotDispatched(PaymentReversed::class);

    Log::shouldHaveReceived('warning')
        ->with('Payment reversal for an order settled outside this instance; nothing recorded, operations notified.', [
            'order_id' => $order->id,
            'brand_id' => $brand->id,
            'legacy_source' => 'eventula',
            'payment_id' => $payment->id,
            'provider' => 'stripe',
            'provider_reference' => 're_eventula_1',
            'kind' => 'external_refund',
            'status' => 'final',
            // 11900 minor units of EUR, as the charge's amount_refunded says.
            'amount' => '119.00',
        ])
        ->once();

    legacyOrderAssertNoticeRaised($holder, $order);
});

it('logs a Stripe dispute on an Eventula sale and hands it to operations without reviving a receivable', function (): void {
    $brand = $this->withBrand();
    config(['services.stripe.webhook_secret' => LEGACY_ORDER_STRIPE_SECRET]);
    $holder = legacyOrderOperationsHolder($brand->id);
    [$order, $payment] = legacyOrderWithStripePayment();

    Queue::fake();
    Event::fake([OrderRefunded::class, PaymentReversed::class]);

    // Born lost: Stripe's shape for a SEPA return, final at once — the
    // path that would otherwise move the order to payment_reversed and
    // start the repayment deadline.
    legacyOrderStripePost('charge.dispute.created', 'dispute', [
        'id' => 'dp_eventula_1',
        'amount' => 11900,
        'currency' => 'eur',
        'charge' => 'ch_eventula_1',
        'payment_intent' => 'pi_eventula_1',
        'reason' => 'insufficient_funds',
        'status' => 'lost',
        'created' => Carbon::parse('2026-09-07 09:00:00')->getTimestamp(),
        'balance_transactions' => [['fee' => 1500]],
    ])->assertOk();

    $after = Order::withoutBrandScope()->findOrFail($order->id);

    expect($after->status)->toBe(OrderStatus::Paid)
        ->and(Payment::withoutBrandScope()->findOrFail($payment->id)->status)->toBe(PaymentStatus::Succeeded)
        ->and(PaymentReversal::withoutBrandScope()->count())->toBe(0);

    Event::assertNotDispatched(OrderRefunded::class);
    Event::assertNotDispatched(PaymentReversed::class);

    legacyOrderAssertNoticeRaised($holder, $order);
});

it('refuses to cancel a legacy order for an unpaid reversal', function (): void {
    $this->withBrand();
    // payment_reversed, so the ordinary "only a payment_reversed order"
    // guard lets it through and only the legacy marker can refuse it — the
    // state a webhook could have written before the reversal guard existed.
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create();
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    Event::fake([OrderCancelled::class]);

    expect(fn () => app(CancelOrderForUnpaidReversal::class)->handle($order))
        ->toThrow(RuntimeException::class, "Order [{$order->id}] was settled outside this instance (eventula); it cannot be cancelled here.");

    expect($order->refresh()->status)->toBe(OrderStatus::PaymentReversed);
    Event::assertNotDispatched(OrderCancelled::class);
});

it('422s the billing-address retrofit for a legacy order and leaves the party as it was', function (): void {
    [, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders', 'commerce.issue-invoices']);

    $this->withBrand();
    // Over the 250 € small-amount ceiling with no postal address: exactly
    // the order the retrofit form exists for, were it not legacy.
    $party = BillingPartyData::ofAccount('Erika Musterfrau', 'erika@musterfrau.example');
    $order = Order::factory()->legacy('eventula', 'purchase:4711')->create([
        'settles_type' => 'cart',
        'total_net' => '210.08',
        'total_tax' => '39.92',
        'total_gross' => '250.01',
        'billing_party' => $party,
    ]);
    OrderLine::factory()->forOrder($order)->create();

    $this->actingAs($admin)
        ->postJson("http://admin.commerce.test/admin/orders/{$order->id}/billing-address", [
            'recipientName' => 'Erika Musterfrau',
            'addressLine' => 'Hauptstraße 1',
            'postalCode' => '10115',
            'city' => 'Berlin',
            'countryCode' => 'DE',
        ])
        ->assertStatus(422)
        ->assertInvalid(['billing' => 'settled outside this instance']);

    $after = Order::withoutBrandScope()->findOrFail($order->id);

    expect($after->billing_party?->addressLine)->toBeNull()
        ->and($after->billing_party?->recipientName)->toBe('Erika Musterfrau')
        ->and(Invoice::withoutBrandScope()->where('order_id', $order->id)->count())->toBe(0)
        ->and(InvoiceNumberRange::withoutBrandScope()->count())->toBe(0);
});
