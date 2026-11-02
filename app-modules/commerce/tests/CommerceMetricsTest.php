<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\CartExpired;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Events\PaymentAttemptAbandoned;
use Konventix\Commerce\Events\PaymentFailed;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Events\PaymentReversalRecorded;
use Konventix\Commerce\Events\StockExhausted;
use Konventix\Commerce\Jobs\AdmitWaitingRoomBatch;
use Konventix\Commerce\Metrics\CommerceMetrics;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\AbandonedCheckouts;
use Konventix\Commerce\WaitingRoom\AdmitFromWaitingRoom;
use Konventix\Commerce\WaitingRoom\ClientCookie;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Platform\Models\Brand;
use Laravel\Pennant\Feature;
use Prometheus\CollectorRegistry;
use Prometheus\RenderTextFormat;

/**
 * Commerce's own numbers (ADR-0059, SPEC.md "Observability"): counters from
 * the module's events, gauges read at scrape time. Brands appear as slugs,
 * money only as aggregate cents per brand and currency, never a person.
 * GitLab #173, #111, #168.
 */
function commerceMetricsRendered(): string
{
    return (new RenderTextFormat)->render(app(CollectorRegistry::class)->getMetricFamilySamples());
}

function commerceMetricsScrape(): string
{
    refreshGaugeSnapshots();

    config()->set('health.endpoint_secret', 'metrics-test-secret');

    return test()->withHeader('Authorization', 'Bearer metrics-test-secret')->get('/metrics')->assertOk()->getContent();
}

it('counts orders by outcome and paid cents by currency per brand slug', function (): void {
    $brand = $this->withBrand();

    event(new OrderPlaced('01ORDER', $brand->id, 'registration', '01REG', '10.00', '11.90', 'EUR', now()->toIso8601String()));
    event(new OrderPaid('01ORDER', $brand->id, 'registration', '01REG', '11.90', 'EUR', now()->toIso8601String(), 'stripe'));
    event(new OrderCancelled('01ORDER', $brand->id, 'registration', '01REG', null, 'operator', null, now()->toIso8601String()));

    $rendered = commerceMetricsRendered();

    expect($rendered)
        ->toContain('konventix_orders_total{brand="'.$brand->slug.'",outcome="placed"} 1')
        ->toContain('konventix_orders_total{brand="'.$brand->slug.'",outcome="paid"} 1')
        ->toContain('konventix_orders_total{brand="'.$brand->slug.'",outcome="cancelled"} 1')
        ->toContain('konventix_order_paid_amount_cents_total{brand="'.$brand->slug.'",currency="EUR"} 1190');
});

it('counts an abandoned checkout as abandoned, never as cancelled (D-CHK-05)', function (): void {
    $brand = $this->withBrand();

    event(new OrderCancelled('01ABANDONED', $brand->id, 'cart', '01CART', null, AbandonedCheckouts::REASON, null, now()->toIso8601String()));
    event(new OrderCancelled('01CANCELLED', $brand->id, 'cart', '01CART2', null, 'payment_window_expired', null, now()->toIso8601String()));

    expect(commerceMetricsRendered())
        ->toContain('konventix_orders_total{brand="'.$brand->slug.'",outcome="abandoned"} 1')
        ->toContain('konventix_orders_total{brand="'.$brand->slug.'",outcome="cancelled"} 1');
});

it('counts an abandoned payment attempt apart from a failed one (D-CHK-02)', function (): void {
    $brand = $this->withBrand();

    event(new PaymentAttemptAbandoned('01PAY', '01ORDER', $brand->id, 'stripe', 'checkout_expired', null, now()->toIso8601String(), '11.90', 'EUR', null));
    event(new PaymentAttemptAbandoned('01PAY2', '01ORDER', $brand->id, 'stripe', 'superseded', null, now()->toIso8601String(), '11.90', 'EUR', null));

    expect(commerceMetricsRendered())
        ->toContain('konventix_payments_total{brand="'.$brand->slug.'",provider="stripe",outcome="abandoned"} 2')
        ->not->toContain('outcome="failed"');
});

it('counts payments by provider and outcome', function (): void {
    $brand = $this->withBrand();

    event(new PaymentReceived('01PAY', '01ORDER', $brand->id, '11.90', 'EUR', 'stripe', 'pi_1', now()->toIso8601String()));
    event(new PaymentFailed('01PAY', '01ORDER', $brand->id, 'mollie', 'declined', now()->toIso8601String()));
    event(new PaymentReversalRecorded('01REV', '01PAY', '01ORDER', $brand->id, 'refund', 'settled', '11.90', 'EUR', 'stripe', 're_1', null, now()->toIso8601String()));

    expect(commerceMetricsRendered())
        ->toContain('konventix_payments_total{brand="'.$brand->slug.'",provider="stripe",outcome="received"} 1')
        ->toContain('konventix_payments_total{brand="'.$brand->slug.'",provider="mollie",outcome="failed"} 1')
        ->toContain('konventix_payments_total{brand="'.$brand->slug.'",provider="stripe",outcome="reversed"} 1');
});

it('counts expired carts and exhausted stock', function (): void {
    $brand = $this->withBrand();

    event(new CartExpired('01CART', $brand->id, '01USER', now()->toIso8601String()));
    event(new StockExhausted('01VAR', '01PROD', $brand->id, now()->toIso8601String()));

    expect(commerceMetricsRendered())
        ->toContain('konventix_carts_expired_total{brand="'.$brand->slug.'"} 1')
        ->toContain('konventix_stock_exhausted_total{brand="'.$brand->slug.'"} 1');
});

it('labels an unknown brand id as unknown rather than failing the event', function (): void {
    event(new StockExhausted('01VAR', '01PROD', '01NOSUCHBRAND', now()->toIso8601String()));

    expect(commerceMetricsRendered())->toContain('konventix_stock_exhausted_total{brand="unknown"} 1');
});

it('reports pending payments per brand at scrape time', function (): void {
    $brand = $this->withBrand();
    Order::factory()->count(2)->create(['brand_id' => $brand->id, 'status' => OrderStatus::Pending]);
    Order::factory()->create(['brand_id' => $brand->id, 'status' => OrderStatus::Paid]);

    expect(commerceMetricsScrape())->toContain('konventix_payments_pending{brand="'.$brand->slug.'"} 2');
});

it('reports zero pending payments for a brand once none are pending', function (): void {
    // The registry only ever sets the rows the closure hands it, and the
    // storage keeps a series until it is overwritten. A row emitted only
    // while something is pending outlives the condition: on dev a cancelled
    // test checkout left `payments_pending{brand="sxlan"} 1` standing for
    // two days against an empty table, and KonventixWebhookSilence with it
    // (2026-09-13). Two scrapes through one registry, as two scrapes of one
    // running instance share one Redis.
    $brand = $this->withBrand();
    $order = Order::factory()->create(['brand_id' => $brand->id, 'status' => OrderStatus::Pending]);

    expect(commerceMetricsScrape())->toContain('konventix_payments_pending{brand="'.$brand->slug.'"} 1');

    $order->update(['status' => OrderStatus::Cancelled]);

    expect(commerceMetricsScrape())->toContain('konventix_payments_pending{brand="'.$brand->slug.'"} 0');
});

it('reports every brand on the pending payments gauge, not only those with a pending order', function (): void {
    $quiet = $this->withBrand();
    $busy = Brand::factory()->create();
    Order::factory()->create(['brand_id' => $busy->id, 'status' => OrderStatus::Pending]);

    $scrape = commerceMetricsScrape();

    expect($scrape)
        ->toContain('konventix_payments_pending{brand="'.$quiet->slug.'"} 0')
        ->toContain('konventix_payments_pending{brand="'.$busy->slug.'"} 1');
});

it('reports waiting room depth, admissions and the last admission per brand', function (): void {
    $brand = $this->withBrand();
    Feature::for($brand)->activate('commerce:waiting-room');
    $store = app(WaitingRoomStore::class);
    $store->enqueue($brand->id, 'T1', '/shop', null);
    $store->enqueue($brand->id, 'T2', '/shop', null);

    (new AdmitWaitingRoomBatch($brand->id))->handle(app(AdmitFromWaitingRoom::class), $store);

    $scrape = commerceMetricsScrape();
    $slug = preg_quote($brand->slug, '/');

    // How many of the two the batch admits is the brand's setting, so the
    // assertions are on presence and sanity, not on an exact count.
    expect($scrape)
        ->toMatch('/konventix_waiting_room_depth\{brand="'.$slug.'"\} [012]\n/')
        ->toMatch('/konventix_waiting_room_admissions_total\{brand="'.$slug.'"\} [12]\n/')
        ->toMatch('/konventix_waiting_room_last_admission_timestamp_seconds\{brand="'.$slug.'"\} 1\d{9}/');
});

it('counts refused waiting room tickets per brand and cap', function (): void {
    $brand = $this->withBrand();
    $this->activateFeature('commerce:waiting-room', $brand);
    config(['commerce.waiting_room.client_cap' => 1, 'commerce.waiting_room.ip_cap' => 1]);

    // First arrival, no cookie: IP counter 1 <= 1, client counter 1 <= 1,
    // ticket issued and the browser cookie handed out.
    $first = $this->get('/shop');
    $first->assertRedirectContains('/waiting-room');
    $clientCookie = $first->getCookie(ClientCookie::NAME)?->getValue();
    expect($clientCookie)->not->toBeNull();

    // Same browser again: the network is not charged, client counter 2 > 1.
    $this->withCookie(ClientCookie::NAME, $clientCookie)->get('/shop')->assertStatus(429);

    // A cookie-less arrival from the same address: IP counter 2 > 1.
    $this->defaultCookies = [];
    $this->get('/shop')->assertStatus(429);

    // One refusal per cap. No forgetScopedInstances() before the scrape:
    // under test the registry is InMemory and bound scoped, so forgetting
    // scoped instances would drop the very counts being asserted.
    expect(commerceMetricsScrape())
        ->toContain('konventix_waiting_room_tickets_refused_total{brand="'.$brand->slug.'",cap="client"} 1')
        ->toContain('konventix_waiting_room_tickets_refused_total{brand="'.$brand->slug.'",cap="ip"} 1');
});

it('seeds the webhook last-received timestamp once and keeps a real one', function (): void {
    config()->set('services.stripe.secret', 'sk_test_configured');
    config()->set('services.stripe.webhook_secret', 'whsec_configured');
    $this->withBrand();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    config(['cache.stores.persistent-probe' => ['driver' => 'array'], 'cache.persistent_store' => 'persistent-probe']);

    $first = commerceMetricsScrape();

    // The seed and the stamp live on the persistent store, not the evictable cache.
    expect(Cache::store('persistent-probe')->get(CommerceMetrics::WEBHOOK_SEEDED_KEY))->not->toBeNull()
        ->and(Cache::get(CommerceMetrics::WEBHOOK_SEEDED_KEY))->toBeNull();

    preg_match('/konventix_payment_webhook_last_received_timestamp_seconds\{provider="stripe"\} (\d+)/', $first, $m);
    expect($m)->toHaveCount(2);
    $seeded = (int) $m[1];

    Cache::store('persistent-probe')->forever(CommerceMetrics::webhookReceivedKey('stripe'), 1_800_000_000);
    $this->travel(1)->hours();

    $second = commerceMetricsScrape();

    expect($second)
        ->toContain('konventix_payment_webhook_last_received_timestamp_seconds{provider="stripe"} 1800000000')
        ->toContain('konventix_payment_webhook_last_received_timestamp_seconds{provider="mollie"} '.$seeded);
});

it('emits no webhook silence series at all when no provider is configured', function (): void {
    $this->withBrand();

    expect(commerceMetricsScrape())->not->toContain('konventix_payment_webhook_last_received_timestamp_seconds');
});

it('emits only the mollie row once a mollie settlement account exists', function (): void {
    $this->withBrand();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();

    $scrape = commerceMetricsScrape();

    expect($scrape)
        ->toContain('konventix_payment_webhook_last_received_timestamp_seconds{provider="mollie"}')
        ->not->toContain('konventix_payment_webhook_last_received_timestamp_seconds{provider="stripe"}')
        ->not->toContain('konventix_payment_webhook_last_received_timestamp_seconds{provider="unzer"}');
});

it('counts open and overdue deferred orders per brand and provider, zero included, and keeps them out of payments_pending', function (): void {
    // ADR-0071 §7: an open transfer is console business, never webhook
    // silence — `payments_pending` must not count it, or
    // KonventixWebhookSilence lights for money no PSP will ever report.
    $this->travelTo(Carbon::parse('2026-09-28 12:00:00'));
    $brand = $this->withBrand();

    $open = Order::factory()->create(['status' => OrderStatus::Pending, 'settlement_due_on' => '2026-10-05']);
    deferredPendingPayment($open);
    $overdue = Order::factory()->create(['status' => OrderStatus::Pending, 'settlement_due_on' => '2026-09-27']);
    deferredPendingPayment($overdue);
    $door = Order::factory()->create(['status' => OrderStatus::Pending]);
    deferredPendingPayment($door, SettlementAccount::PROVIDER_ON_SITE);
    // Paid since, with its stray row expired: counted nowhere.
    $settled = Order::factory()->paid()->create();
    deferredPendingPayment($settled)->forceFill(['status' => PaymentStatus::Expired])->save();
    // An ordinary unpaid order: the only one payments_pending counts.
    Order::factory()->create(['status' => OrderStatus::Pending]);

    $slug = $brand->slug;

    expect(commerceMetricsScrape())
        ->toContain('konventix_deferred_orders_open{brand="'.$slug.'",provider="bank_transfer"} 2')
        ->toContain('konventix_deferred_orders_open{brand="'.$slug.'",provider="on_site"} 1')
        ->toContain('konventix_deferred_orders_overdue{brand="'.$slug.'",provider="bank_transfer"} 1')
        ->toContain('konventix_deferred_orders_overdue{brand="'.$slug.'",provider="on_site"} 0')
        ->toContain('konventix_payments_pending{brand="'.$slug.'"} 1');
});

it('writes zero deferred rows for a brand with none, so a series never outlives its orders', function (): void {
    $brand = $this->withBrand();

    expect(commerceMetricsScrape())
        ->toContain('konventix_deferred_orders_open{brand="'.$brand->slug.'",provider="bank_transfer"} 0')
        ->toContain('konventix_deferred_orders_open{brand="'.$brand->slug.'",provider="on_site"} 0')
        ->toContain('konventix_deferred_orders_overdue{brand="'.$brand->slug.'",provider="bank_transfer"} 0')
        ->toContain('konventix_deferred_orders_overdue{brand="'.$brand->slug.'",provider="on_site"} 0');
});

it('reads overdue off the brand\'s own calendar day, not the UTC one', function (): void {
    // The due day is a calendar day in the brand's zone (the one
    // `PaymentWindow::endsFor()` ends it in): it is overdue once that day
    // has fully passed there, whatever the UTC date says.
    $brand = $this->withBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'Test Brand',
        fromAddress: 'no-reply@example.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));

    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'settlement_due_on' => '2026-09-28']);
    deferredPendingPayment($order);
    $overdue = 'konventix_deferred_orders_overdue{brand="'.$brand->slug.'",provider="bank_transfer"} ';

    // 23:30 on the due day in Berlin: still the due day, not overdue.
    $this->travelTo(Carbon::parse('2026-09-28 23:30:00', 'Europe/Berlin'));
    expect(commerceMetricsScrape())->toContain($overdue.'0');

    // 00:30 the next morning in Berlin, still the 28th in UTC: overdue.
    $this->travelTo(Carbon::parse('2026-09-29 00:30:00', 'Europe/Berlin'));
    expect(commerceMetricsScrape())->toContain($overdue.'1');
});

/**
 * #535: a hosted payment whose session has long expired while the provider
 * has sent nothing since it started. Stripe is configured, the persistent
 * store is an array one so the "last webhook" stamp can be set directly.
 */
function awaitingWebhookSetUp(): void
{
    config()->set('services.stripe.secret', 'sk_test_configured');
    config()->set('services.stripe.webhook_secret', 'whsec_configured');
    config(['cache.stores.persistent-probe' => ['driver' => 'array'], 'cache.persistent_store' => 'persistent-probe']);
}

function awaitingWebhookPayment(int $minutesOld, array $order = [], array $payment = []): Payment
{
    $created = now()->subMinutes($minutesOld);
    $orderModel = Order::factory()->create(['status' => OrderStatus::Pending, 'created_at' => $created, ...$order]);

    return Payment::factory()->create([
        'order_id' => $orderModel->id,
        'provider' => 'stripe',
        'status' => PaymentStatus::Pending,
        'created_at' => $created,
        ...$payment,
    ]);
}

it('counts a hosted Stripe payment that is overdue and newer than the last webhook', function (): void {
    awaitingWebhookSetUp();
    $this->withBrand();
    Cache::store('persistent-probe')->forever(CommerceMetrics::webhookReceivedKey('stripe'), now()->subHours(5)->getTimestamp());
    awaitingWebhookPayment(46);

    expect(commerceMetricsScrape())->toContain('konventix_payments_awaiting_webhook{provider="stripe"} 1');
});

it('does not count what is young, unopened, cancelled, settled or older than the last webhook', function (): void {
    awaitingWebhookSetUp();
    $this->withBrand();
    Cache::store('persistent-probe')->forever(CommerceMetrics::webhookReceivedKey('stripe'), now()->subMinutes(100)->getTimestamp());

    awaitingWebhookPayment(44);
    awaitingWebhookPayment(60, payment: ['external_id' => null]);
    awaitingWebhookPayment(60, payment: ['external_id' => '']);
    awaitingWebhookPayment(60, order: ['status' => OrderStatus::Cancelled]);
    awaitingWebhookPayment(60, payment: ['status' => PaymentStatus::Failed]);
    awaitingWebhookPayment(120); // created before the webhook at -100 minutes

    expect(commerceMetricsScrape())->toContain('konventix_payments_awaiting_webhook{provider="stripe"} 0');
});

it('measures the last webhook from the seed when none was ever recorded', function (): void {
    awaitingWebhookSetUp();
    $this->withBrand();
    $this->travelTo(now()->subHours(2));
    commerceMetricsScrape(); // seeds "since deploy" two hours ago
    $this->travelBack();

    awaitingWebhookPayment(150); // created before the seed: not counted
    awaitingWebhookPayment(60);  // created after the seed: counted

    expect(commerceMetricsScrape())->toContain('konventix_payments_awaiting_webhook{provider="stripe"} 1');
});

it('writes the awaiting-webhook row for every configured provider only', function (): void {
    awaitingWebhookSetUp();
    $this->withBrand();

    expect(commerceMetricsScrape())
        ->toContain('konventix_payments_awaiting_webhook{provider="stripe"} 0')
        ->not->toContain('konventix_payments_awaiting_webhook{provider="mollie"}')
        ->not->toContain('konventix_payments_awaiting_webhook{provider="unzer"}');
});

it('stops counting a payment 75 minutes after it became overdue (#560)', function (): void {
    awaitingWebhookSetUp();
    $this->withBrand();
    Cache::store('persistent-probe')->forever(CommerceMetrics::webhookReceivedKey('stripe'), now()->subHours(5)->getTimestamp());

    awaitingWebhookPayment(119); // 45 overdue + 75 window = 120: still counted
    awaitingWebhookPayment(121); // past the window: the cart sweep's case, not a silent webhook

    expect(commerceMetricsScrape())->toContain('konventix_payments_awaiting_webhook{provider="stripe"} 1');
});

it('moves the counting window with a raised overdue age (#560)', function (): void {
    awaitingWebhookSetUp();
    config(['commerce.metrics.webhook_overdue_minutes' => 90]);
    $this->withBrand();
    Cache::store('persistent-probe')->forever(CommerceMetrics::webhookReceivedKey('stripe'), now()->subHours(5)->getTimestamp());

    awaitingWebhookPayment(89);  // not yet overdue
    awaitingWebhookPayment(160); // 90 + 75 = 165: counted
    awaitingWebhookPayment(170); // past the window

    expect(commerceMetricsScrape())->toContain('konventix_payments_awaiting_webhook{provider="stripe"} 1');
});
