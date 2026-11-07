<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\PaymentReversalRecorded;
use Konventix\Commerce\Events\PaymentReversed;
use Konventix\Commerce\Events\PaymentUnapplied;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;

/**
 * ADR-0057 point 8: "Operator and payer both see it." The operator gets the
 * `commerce.operations-notice` kinds `dispute-opened`, `payment-reversed`
 * and `payment-unapplied`; the payer gets `commerce.payment-reversed` — the
 * amount, the provider's reason in plain words, the deadline and the pay
 * link. "The reason strings are bank and network codes; the mail informs,
 * it does not accuse."
 *
 * Helper names prefixed: Pest helpers are process-global
 * (`.ai/rules/tests.md`).
 */
function reversalMailsRecipient(string $brandId, ?string $locale = null): User
{
    // The account carries the locale too: `SendMessage` resolves the
    // recipient's effective locale from `users.locale` (ADR-0068 §5).
    $user = User::factory()->create(['locale' => $locale]);

    // Messaging's recipient read model has no factory — rows exist only
    // through `ProjectRecipient`'s projection (`Recipient`'s own docblock).
    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $locale ?? $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

/**
 * The brand's shop manager and the operator's console admin. Returns the
 * admin: the operators' notices are chains since #649 AP5, whose stage 1 is
 * the admins (D-NTF-06); the shop manager hears four hours later.
 */
function reversalMailsOperator(string $brandId): User
{
    PermissionModel::query()->firstOrCreate(['name' => 'commerce.manage-products', 'guard_name' => 'web']);

    $role = Role::query()->create(['name' => 'Reversal Manager', 'guard_name' => 'web', 'brand_id' => $brandId]);
    $role->givePermissionTo(['commerce.manage-products']);

    $user = reversalMailsRecipient($brandId);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return commerceNoticeAdmin($brandId);
}

function reversalMailsEvent(Order $order, string $reasonCode = 'AM04', ?string $repayDueOn = null): PaymentReversed
{
    return new PaymentReversed(
        reversalId: (string) Str::ulid(),
        paymentId: (string) Str::ulid(),
        orderId: $order->id,
        brandId: $order->brand_id,
        settlesType: $order->settles_type,
        settlesId: $order->settles_id,
        kind: 'return',
        amount: '119.00',
        currency: 'EUR',
        settlementMethod: 'mollie',
        settlementAccountId: null,
        providerReference: 'chb_test_1',
        reasonCode: $reasonCode,
        repayDueOn: $repayDueOn ?? now()->addDays(7)->toDateString(),
        reversedAt: now()->toIso8601String(),
    );
}

function reversalMailsRecorded(Order $order, string $kind, string $status): PaymentReversalRecorded
{
    return new PaymentReversalRecorded(
        reversalId: (string) Str::ulid(),
        paymentId: (string) Str::ulid(),
        orderId: $order->id,
        brandId: $order->brand_id,
        kind: $kind,
        status: $status,
        amount: '119.00',
        currency: 'EUR',
        provider: 'stripe',
        providerReference: 'dp_test_1',
        reasonCode: 'insufficient_funds',
        occurredAt: now()->toIso8601String(),
    );
}

it('tells the payer their money was taken back, with the deadline and a pay link', function (): void {
    $brand = $this->withBrand();
    $payer = reversalMailsRecipient($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'registration', 'payer_user_id' => $payer->id]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    $dueOn = now()->addDays(7);

    event(reversalMailsEvent($order, repayDueOn: $dueOn->toDateString()));

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job) use ($order, $payer, $dueOn): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.payment-reversed'
            && $job->message->recipientId === $payer->id
            && $payload['orderNumberShort'] === strtoupper(substr($order->id, -8))
            && $payload['amount'] === '119.00'
            && $payload['currency'] === 'EUR'
            && $payload['dueOn'] === $dueOn->format('d.m.Y')
            && str_contains($payload['payUrl'], '/pay/registration/'.$order->settles_id)
            && str_ends_with($payload['ordersUrl'], '/my/orders')
            // Task 9 of the 2026-09-21 bugfix round: the order's own page
            // beside the list.
            && str_ends_with($payload['orderUrl'], '/my/orders/'.$order->id);
    });
});

it('maps a known return code to a plain, non-accusatory sentence in both languages', function (): void {
    $brand = $this->withBrand();
    $payer = reversalMailsRecipient($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => $payer->id]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    event(reversalMailsEvent($order, reasonCode: 'AM04'));

    $job = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-reversed-manual',
    )->first();

    $payload = $job->message->payload->toArray();

    expect($payload['reasonDe'])->toContain('gedeckt')
        ->and($payload['reasonEn'])->toContain('funds')
        // "informs, does not accuse": no second person, no blame.
        ->and($payload['reasonDe'])->not->toContain('Sie haben')
        ->and($payload['payUrl'])->toBeNull();
});

it('falls back to a neutral sentence for a reason code it does not know', function (): void {
    $brand = $this->withBrand();
    $payer = reversalMailsRecipient($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => $payer->id]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    event(reversalMailsEvent($order, reasonCode: 'ZZ99'));

    $job = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-reversed-manual',
    )->first();

    $payload = $job->message->payload->toArray();

    expect($payload['reasonDe'])->not->toContain('ZZ99')
        ->and($payload['reasonDe'])->not->toBe('')
        ->and($payload['reasonEn'])->not->toBe('');
});

it('renders the reversal mail in the payer\'s own locale', function (): void {
    $brand = $this->withBrand();
    $payer = reversalMailsRecipient($brand->id, 'en');
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => $payer->id]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    event(reversalMailsEvent($order));

    $job = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-reversed-manual',
    )->sole();

    expect($job->message->recipientLocale)->toBe('en')
        ->and(app(TemplateRenderer::class)->render($job->message)->subject)->toContain('was reversed');
});

it('sends no payer mail for an order with no payer', function (): void {
    $brand = $this->withBrand();
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => null]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();

    event(reversalMailsEvent($order));

    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('tells the operators a dispute was opened, without a payer mail', function (): void {
    $brand = $this->withBrand();
    $holder = reversalMailsOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => null]);

    event(reversalMailsRecorded($order, kind: 'dispute', status: 'open'));

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job) use ($holder, $order): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.operations-notice'
            && $job->message->recipientId === $holder->id
            && $payload['kind'] === 'dispute-opened'
            // Absolute even without an `admin_host` on the operator (Task 9
            // of the 2026-09-21 bugfix round, `Operations\AdminUrl`).
            && str_starts_with($payload['url'], rtrim((string) config('app.url'), '/').'/')
            && str_ends_with($payload['url'], '/admin/orders/'.$order->id);
    });

    Queue::assertNotPushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-reversed',
    );
});

it('tells the operators a reversal became final', function (): void {
    $brand = $this->withBrand();
    $holder = reversalMailsOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => null]);

    event(reversalMailsRecorded($order, kind: 'return', status: 'final'));

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job) use ($holder): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.operations-notice'
            && $job->message->recipientId === $holder->id
            && $payload['kind'] === 'payment-reversed';
    });
});

it('says nothing at all about a dispute the organizer won', function (): void {
    $brand = $this->withBrand();
    reversalMailsOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => null]);

    event(reversalMailsRecorded($order, kind: 'dispute', status: 'withdrawn'));

    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('says nothing about an external refund, whose own path already reports it', function (): void {
    $brand = $this->withBrand();
    reversalMailsOperator($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => null]);

    event(reversalMailsRecorded($order, kind: 'external_refund', status: 'final'));

    Queue::assertNotPushed(SendQueuedMessage::class);
});

it('tells the operators about money that arrived for a cancelled order', function (): void {
    $brand = $this->withBrand();
    $holder = reversalMailsOperator($brand->id);
    // The notice listener is queued after commit (#718): let it run in-process
    // and keep only the mail it raises.
    Queue::fake([SendQueuedMessage::class]);

    $order = Order::factory()->create(['settles_type' => 'cart', 'payer_user_id' => null]);

    event(new PaymentUnapplied(
        paymentId: (string) Str::ulid(),
        orderId: $order->id,
        brandId: $brand->id,
        amount: '119.00',
        currency: 'EUR',
        provider: 'stripe',
        settlementAccountId: null,
        receivedAt: now()->toIso8601String(),
    ));

    Queue::assertPushedOn('messaging', SendQueuedMessage::class, function (SendQueuedMessage $job) use ($holder): bool {
        $payload = $job->message->payload->toArray();

        return $job->message->templateKey === 'commerce.operations-notice'
            && $job->message->recipientId === $holder->id
            && $payload['kind'] === 'payment-unapplied';
    });
});

it('promises a cart order no pay link, and names the ways the organizer can take the money', function (): void {
    // Controller ruling on C1: repaying a reversed *cart* order online is a
    // follow-up ("Warenkorb-Bestellung nach Rueckbuchung erneut bezahlbar"),
    // and `CheckoutController` is addressed by registration ULID only — so
    // the cart mail must not promise a link that would answer 409. It names
    // the account page and the manual routes instead, and keeps the
    // deadline (ADR-0057 point 4).
    $brand = $this->withBrand();
    $payer = reversalMailsRecipient($brand->id, 'de');
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'cart', 'payer_user_id' => $payer->id]);
    $order->forceFill(['status' => OrderStatus::PaymentReversed])->save();
    $dueOn = now()->addDays(7);

    event(reversalMailsEvent($order, repayDueOn: $dueOn->toDateString()));

    $job = Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-reversed-manual',
    )->sole();

    $payload = $job->message->payload->toArray();

    expect($payload['payUrl'])->toBeNull()
        ->and($payload['dueOn'])->toBe($dueOn->format('d.m.Y'))
        ->and(str_ends_with($payload['ordersUrl'], '/my/orders'))->toBeTrue()
        ->and($payload['orderUrl'])->toEndWith('/my/orders/'.$order->id);

    $rendered = app(TemplateRenderer::class)->render($job->message);

    expect($rendered->body)->not->toContain('/pay/registration/')
        ->and($rendered->body)->toContain('Überweisung');
});

it('sends no payer mail for a reversal on an order that is not payment_reversed', function (): void {
    // `RecordPaymentReversal` emits `PaymentReversed` even when the order is
    // cancelled, refunded or already reversed — the money really did leave,
    // and the operator notice and the console entry are owed regardless.
    // The *payer* mail is not: telling someone whose order was already
    // refunded that "your order stands, please pay by <date>" asks for money
    // nobody owes (I4).
    $brand = $this->withBrand();
    $payer = reversalMailsRecipient($brand->id);
    Queue::fake();

    $order = Order::factory()->paid()->create(['settles_type' => 'registration', 'payer_user_id' => $payer->id]);
    $order->forceFill(['status' => OrderStatus::Refunded])->save();

    event(reversalMailsEvent($order));

    Queue::assertNotPushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === 'commerce.payment-reversed',
    );
});
