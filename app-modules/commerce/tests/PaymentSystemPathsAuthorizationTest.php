<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Konventix\Commerce\Actions\RecordPaymentFailure;
use Konventix\Commerce\Actions\RecordPaymentReversal;
use Konventix\Commerce\Actions\RecordPaymentSuccess;
use Konventix\Commerce\Actions\RecordProviderTransactionId;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Enums\ReversalKind;
use Konventix\Commerce\Enums\ReversalStatus;
use Konventix\Commerce\Events\OrderLineSettled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\PaymentReceived;
use Konventix\Commerce\Http\Controllers\Api\MollieWebhookController;
use Konventix\Commerce\Http\Controllers\Api\StripeWebhookController;
use Konventix\Commerce\Http\Controllers\Api\UnzerWebhookController;
use Konventix\Commerce\Jobs\RelayRefundEvents;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\WebhookOrdersQuery;
use Konventix\Commerce\Queries\WebhookPaymentsQuery;
use Konventix\Commerce\Queries\WebhookSettlementAccountsQuery;
use Konventix\Commerce\Settlement\Stripe\StripeApi;
use Konventix\Commerce\Settlement\Stripe\StripeCheckoutSession;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for the payment system paths (spec §3.3): the four Actions the
 * webhooks, `commerce:reconcile-payments` and the refund relay record
 * settlement truth with are system-only — a person is refused even with the
 * capability — and each entry point runs as its named system actor. The
 * behaviour itself stays pinned by StripeWebhookTest, PaymentLifecycleTest,
 * PaymentReconciliationTest, PaymentReversalTest and the adapter tests.
 */
const PAYMENT_SYSTEM_PATHS_SECRET = 'whsec_system_paths';

/** A domain event the relay fan-out can carry; scalars only, like the real ones. */
final class PaymentSystemPathsProbeEvent
{
    public function __construct(public readonly string $orderId) {}
}

/** The StripeApi seam, answering "paid" for the reconciliation sweep. */
final class PaymentSystemPathsFakeStripe implements StripeApi
{
    public function createCheckoutSession(array $params): StripeCheckoutSession
    {
        return new StripeCheckoutSession(id: 'cs_unused', url: 'https://checkout.stripe.test/unused');
    }

    public function createRefund(array $params): string
    {
        return 're_test_fake';
    }

    public function fetchPaymentIntentReversals(string $paymentIntentId): array
    {
        return ['disputes' => [], 'refunds' => []];
    }

    public function fetchCheckoutSession(string $sessionId): array
    {
        return [
            'status' => 'complete',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_recon_system',
            'payment_intent_status' => 'succeeded',
        ];
    }
}

/**
 * @return array{0: Order, 1: Payment}
 */
function paymentSystemPathsPending(string $externalId = 'cs_system_1'): array
{
    $order = Order::factory()->create([
        'status' => OrderStatus::Pending,
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    $payment = Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'external_id' => $externalId,
        'amount' => '119.00',
        'currency' => 'EUR',
    ]);

    return [$order, $payment];
}

/**
 * @return array{0: Order, 1: Payment}
 */
function paymentSystemPathsPaid(): array
{
    $order = Order::factory()->create([
        'status' => OrderStatus::Paid,
        'total_gross' => '119.00',
        'currency' => 'EUR',
        'paid_at' => now(),
    ]);

    $payment = Payment::factory()->succeeded()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_STRIPE,
        'amount' => '119.00',
        'currency' => 'EUR',
        'provider_transaction_id' => 'pi_system_1',
    ]);

    return [$order, $payment];
}

/**
 * The nine arguments `RecordPaymentReversal::handle()` takes, as a dispute
 * opened against the payment.
 *
 * @return list<mixed>
 */
function paymentSystemPathsReversalArguments(Payment $payment): array
{
    return [
        $payment,
        ReversalKind::Dispute,
        ReversalStatus::Open,
        '119.00',
        'EUR',
        'dp_system_1',
        'fraudulent',
        null,
        Carbon::parse('2026-10-07 09:00:00'),
    ];
}

/**
 * A console person of the brand's operator holding exactly `$permissions`,
 * signed in with a resolved console scope — the strongest person an Action
 * can meet. Mirrors the Sponsoring/Content authorization tests.
 *
 * @param  list<string>  $permissions
 */
function paymentSystemPathsScopedPerson(Brand $brand, array $permissions): User
{
    $operator = Operator::query()->findOrFail($brand->operator_id);
    $operator->forceFill(['admin_host' => 'admin.system-paths.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'System Paths Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->forgetCachedPermissions();
    test()->actingAs($admin->fresh());
    app(ConsoleScope::class)->resolve($operator, $admin);

    return $admin;
}

/**
 * A signed Stripe delivery, computed the way Stripe signs it.
 *
 * @param  array<string, mixed>  $session
 */
function paymentSystemPathsStripePost(string $type, array $session): TestResponse
{
    $payload = json_encode([
        'id' => 'evt_system_1',
        'object' => 'event',
        'type' => $type,
        'data' => ['object' => ['object' => 'checkout.session', ...$session]],
    ], JSON_THROW_ON_ERROR);

    $timestamp = time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, PAYMENT_SYSTEM_PATHS_SECRET);

    return test()->call(
        'POST',
        '/api/commerce/webhooks/stripe',
        server: [
            'HTTP_STRIPE_SIGNATURE' => sprintf('t=%d,v1=%s', $timestamp, $signature),
            'CONTENT_TYPE' => 'application/json',
        ],
        content: $payload,
    );
}

/**
 * Records which actor was current each time `$event` fired. Registered
 * before the partial `Event::fake()` so the real dispatcher keeps it.
 *
 * @param  class-string  $event
 * @return ArrayObject<int, string|null>
 */
function paymentSystemPathsActorsSeenOn(string $event): ArrayObject
{
    $seen = new ArrayObject;

    Event::listen($event, function () use ($seen): void {
        $seen->append(app(ActorContext::class)->current()?->id);
    });

    return $seen;
}

it('refuses RecordPaymentSuccess to a person, audited', function (): void {
    $this->withBrand();
    [$order, $payment] = paymentSystemPathsPending();

    commerceAssertDenied(RecordPaymentSuccess::class, $payment);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('refuses RecordPaymentFailure to a person, audited', function (): void {
    $this->withBrand();
    [, $payment] = paymentSystemPathsPending();

    commerceAssertDenied(RecordPaymentFailure::class, $payment, 'card_declined');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending);
});

it('refuses RecordPaymentReversal to a person, audited', function (): void {
    $this->withBrand();
    [, $payment] = paymentSystemPathsPaid();

    commerceAssertDenied(RecordPaymentReversal::class, ...paymentSystemPathsReversalArguments($payment));

    expect(PaymentReversal::withoutBrandScope()->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Succeeded);
});

it('refuses RecordProviderTransactionId to a person, audited', function (): void {
    $this->withBrand();
    [, $payment] = paymentSystemPathsPending();

    commerceAssertDenied(RecordProviderTransactionId::class, $payment, 'pi_forged');

    expect($payment->fresh()->provider_transaction_id)->toBeNull();
});

it('refuses all four Actions to a person who holds the capability inside a resolved console scope', function (): void {
    $brand = $this->withBrand();
    [, $pending] = paymentSystemPathsPending();
    [, $paid] = paymentSystemPathsPaid();

    paymentSystemPathsScopedPerson($brand, [
        'platform.access-admin',
        'commerce.book-manual-payment',
        'commerce.issue-refunds',
        'commerce.manage-settlement-account',
    ]);

    $dispatcher = app(ActionDispatcher::class);

    // The capability is held and the brand is in scope, and still no: a
    // provider's notification is not a person's to replay.
    expect(fn () => $dispatcher->dispatch(RecordPaymentSuccess::class, $pending))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(RecordPaymentFailure::class, $pending, 'card_declined'))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(RecordPaymentReversal::class, ...paymentSystemPathsReversalArguments($paid)))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->dispatch(RecordProviderTransactionId::class, $pending, 'pi_forged'))->toThrow(AuthorizationDenied::class);

    expect($pending->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($pending->fresh()->provider_transaction_id)->toBeNull()
        ->and(PaymentReversal::withoutBrandScope()->count())->toBe(0);
});

it('runs all four Actions for a named system actor', function (): void {
    $this->withBrand();
    [$settledOrder, $toSettle] = paymentSystemPathsPending('cs_system_settle');
    [, $toFail] = paymentSystemPathsPending('cs_system_fail');
    [, $paid] = paymentSystemPathsPaid();

    Event::fake([OrderPaid::class, OrderLineSettled::class]);

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    $system->dispatch(RecordProviderTransactionId::class, $toSettle, 'pi_system_settle');
    $system->dispatch(RecordPaymentSuccess::class, $toSettle);
    $system->dispatch(RecordPaymentFailure::class, $toFail, 'card_declined');
    $reversal = $system->dispatch(RecordPaymentReversal::class, ...paymentSystemPathsReversalArguments($paid));

    expect($toSettle->fresh()->provider_transaction_id)->toBe('pi_system_settle')
        ->and($toSettle->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($settledOrder->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($toFail->fresh()->status)->toBe(PaymentStatus::Failed)
        ->and($reversal)->toBeInstanceOf(PaymentReversal::class)
        ->and(PaymentReversal::withoutBrandScope()->where('provider_reference', 'dp_system_1')->exists())->toBeTrue();
});

it('records a Stripe settlement as commerce:webhook-stripe', function (): void {
    $this->withBrand();
    config(['services.stripe.webhook_secret' => PAYMENT_SYSTEM_PATHS_SECRET]);
    [$order, $payment] = paymentSystemPathsPending('cs_system_hook');

    $actors = paymentSystemPathsActorsSeenOn(PaymentReceived::class);
    Event::fake([OrderPaid::class, OrderLineSettled::class]);

    app()->instance(StripeApi::class, new PaymentSystemPathsFakeStripe);

    paymentSystemPathsStripePost('checkout.session.completed', [
        'id' => 'cs_system_hook',
        'payment_status' => 'paid',
        'payment_intent' => 'pi_system_hook',
    ])->assertOk()->assertExactJson(['received' => true]);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->fresh()->provider_transaction_id)->toBe('pi_system_hook')
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($actors->getArrayCopy())->toBe(['commerce:webhook-stripe']);
});

it('still acknowledges a Stripe session no payment carries, writing nothing', function (): void {
    $this->withBrand();
    config(['services.stripe.webhook_secret' => PAYMENT_SYSTEM_PATHS_SECRET]);
    [, $payment] = paymentSystemPathsPending('cs_system_known');

    paymentSystemPathsStripePost('checkout.session.completed', [
        'id' => 'cs_somebody_elses',
        'payment_status' => 'paid',
        'payment_intent' => 'pi_somebody_elses',
    ])->assertOk()->assertExactJson(['received' => true]);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Pending)
        ->and($payment->fresh()->provider_transaction_id)->toBeNull();
});

it('reconciles a lost settlement as commerce:reconcile', function (): void {
    $this->withBrand();
    [$order, $payment] = paymentSystemPathsPending('cs_system_recon');

    // The sweep windows on `created_at`, which Eloquent will not backdate.
    DB::table('payments')->where('id', $payment->id)->update(['created_at' => now()->subMinutes(30)]);

    $actors = paymentSystemPathsActorsSeenOn(PaymentReceived::class);
    Event::fake([OrderPaid::class, OrderLineSettled::class]);

    app()->instance(StripeApi::class, new PaymentSystemPathsFakeStripe);

    $this->artisan('commerce:reconcile-payments', ['--pending' => true])->assertSuccessful();

    expect($payment->fresh()->status)->toBe(PaymentStatus::Succeeded)
        ->and($payment->fresh()->provider_transaction_id)->toBe('pi_recon_system')
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($actors->getArrayCopy())->toBe(['commerce:reconcile']);
});

it('relays refund events as commerce:refund-relay and leaves no actor behind', function (): void {
    $actors = paymentSystemPathsActorsSeenOn(PaymentSystemPathsProbeEvent::class);

    (new RelayRefundEvents('order-1', [new PaymentSystemPathsProbeEvent('order-1')]))->handle(app(ActorContext::class));

    expect($actors->getArrayCopy())->toBe(['commerce:refund-relay'])
        ->and(app(ActorContext::class)->current())->toBeNull();
});

it('pins each webhook controller\'s provider literal to the settlement account constant', function (): void {
    expect((new ReflectionClass(StripeWebhookController::class))->getConstant('PROVIDER'))->toBe(SettlementAccount::PROVIDER_STRIPE)
        ->and((new ReflectionClass(MollieWebhookController::class))->getConstant('PROVIDER'))->toBe(SettlementAccount::PROVIDER_MOLLIE)
        ->and((new ReflectionClass(UnzerWebhookController::class))->getConstant('PROVIDER'))->toBe(SettlementAccount::PROVIDER_UNZER);
});

it('hands the webhook Queries to the system actor only', function (): void {
    $brand = $this->withBrand();
    [$order, $payment] = paymentSystemPathsPending('cs_system_query');
    $account = SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_UNZER]);

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:webhook-stripe'));

    expect($system->query(WebhookPaymentsQuery::class, SettlementAccount::PROVIDER_STRIPE)->where('external_id', 'cs_system_query')->first()?->id)->toBe($payment->id)
        ->and($system->query(WebhookPaymentsQuery::class, SettlementAccount::PROVIDER_MOLLIE)->where('external_id', 'cs_system_query')->first())->toBeNull()
        ->and($system->query(WebhookOrdersQuery::class)->find($order->id)?->id)->toBe($order->id)
        ->and($system->query(WebhookSettlementAccountsQuery::class, SettlementAccount::PROVIDER_UNZER)->find($account->id)?->id)->toBe($account->id)
        ->and($system->query(WebhookSettlementAccountsQuery::class, SettlementAccount::PROVIDER_STRIPE)->find($account->id))->toBeNull();

    // A person holding the capabilities is still handed nothing: a row of
    // another brand (or of this one) is absent from a console person's read.
    paymentSystemPathsScopedPerson($brand, [
        'platform.access-admin',
        'commerce.view-orders',
        'commerce.manage-settlement-account',
    ]);

    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(WebhookPaymentsQuery::class, SettlementAccount::PROVIDER_STRIPE)->count())->toBe(0)
        ->and($dispatcher->query(WebhookOrdersQuery::class)->count())->toBe(0)
        ->and($dispatcher->query(WebhookSettlementAccountsQuery::class)->count())->toBe(0);
});

it('refuses the webhook Queries to a person without the capability', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->create());

    $dispatcher = app(ActionDispatcher::class);

    expect(fn () => $dispatcher->query(WebhookPaymentsQuery::class, SettlementAccount::PROVIDER_STRIPE))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->query(WebhookOrdersQuery::class))->toThrow(AuthorizationDenied::class)
        ->and(fn () => $dispatcher->query(WebhookSettlementAccountsQuery::class))->toThrow(AuthorizationDenied::class);
});
