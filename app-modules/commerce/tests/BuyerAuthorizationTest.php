<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Commerce\Actions\StartDeferredSettlement;
use Konventix\Commerce\Actions\StartOrderPayment;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Queries\MyCreditNotesQuery;
use Konventix\Commerce\Queries\MyInvoicesQuery;
use Konventix\Commerce\Queries\MyOrderPaymentsQuery;
use Konventix\Commerce\Queries\MyOrderQuery;
use Konventix\Commerce\Queries\MyOrdersQuery;
use Konventix\Commerce\Queries\MyRegistrationOrderQuery;
use Konventix\Commerce\Queries\OthersRegistrationOrdersQuery;
use Konventix\Commerce\Queries\PublishedProductsQuery;
use Konventix\Commerce\Settlement\OnSiteSettlementAdapter;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Authorization\Exceptions\MissingActor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;

/**
 * ADR-0015 for the buyer and public half of Commerce (spec §3.2): the two
 * Actions the pay pages reach, then one test per buyer Query that another
 * payer's (or another brand's) row is simply absent, then the deliberate
 * change of §5.1 — a forwarded signed invoice link is a 404 for anyone but
 * the payer. The pay pages, my orders, the documents and the shop keep
 * their behaviour pinned by their own existing tests.
 *
 * Helper names prefixed `buyerAuth*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function buyerAuthOrder(User $payer, ?string $registrationId = null): Order
{
    $order = Order::factory()->forPayer($payer->getKey())->create([
        'status' => OrderStatus::Pending,
        'settles_type' => 'registration',
        'settles_id' => $registrationId ?? (string) Str::ulid(),
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    OrderLine::factory()->forOrder($order)->create(['label' => 'Weekend ticket', 'line_gross' => '119.00']);

    return $order->fresh();
}

/**
 * An archived invoice document of `$order`, on the faked `invoices` disk.
 */
function buyerAuthArchivedInvoice(Order $order): Invoice
{
    Storage::fake('invoices');
    Storage::disk('invoices')->put('archive/buyer-auth.pdf', '%PDF-1.4 sealed');

    return Invoice::factory()->create([
        'order_id' => $order->getKey(),
        'invoice_number' => 'KVX-2026-00077',
        'document_path' => 'archive/buyer-auth.pdf',
        'document_disk' => 'invoices',
    ]);
}

/**
 * A credit note of `$order`. `billing_party` and `seller` are NOT NULL and the
 * factory leaves them out, so they are copied from an invoice of the order
 * (as `CreditNoteDocumentTest` does).
 */
function buyerAuthCreditNote(Order $order): CreditNote
{
    $invoice = Invoice::factory()->create(['order_id' => $order->getKey()]);

    return CreditNote::factory()->create([
        'order_id' => $order->getKey(),
        'invoice_id' => $invoice->getKey(),
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
    ]);
}

function buyerAuthInvoiceUrl(Invoice $invoice): string
{
    return URL::temporarySignedRoute(
        'commerce.my.invoice.document',
        now()->addMinutes(30),
        ['invoice' => $invoice->getKey()],
        absolute: false,
    );
}

/**
 * Another brand's row of the same kind, made while that brand is ambient and
 * handed back with the home brand restored.
 */
function buyerAuthInOtherBrand(Closure $make): mixed
{
    return app(BrandContext::class)->withBrand(Brand::factory()->create(), $make);
}

// --- StartDeferredSettlement -------------------------------------------------

it('refuses StartDeferredSettlement to anyone but the order\'s payer, audited', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = buyerAuthOrder(User::factory()->create());

    commerceAssertDenied(StartDeferredSettlement::class, $account, $order, null);

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
});

it('lets the payer start a deferred settlement through the dispatcher', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $payer = User::factory()->create();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = buyerAuthOrder($payer);
    $dueOn = now()->addDays(3)->startOfDay();

    $this->actingAs($payer);

    $payment = app(ActionDispatcher::class)->dispatch(StartDeferredSettlement::class, $account, $order, $dueOn);

    expect($payment->status)->toBe(PaymentStatus::Pending)
        ->and($payment->provider)->toBe('bank_transfer')
        ->and($payment->order_id)->toBe($order->id)
        ->and($order->fresh()->settlement_due_on?->toDateString())->toBe($dueOn->toDateString());
    Event::assertDispatched(OrderSettlementDeferred::class);
});

it('lets a system actor start a deferred settlement', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $account = SettlementAccount::factory()->onSite()->create();
    $order = buyerAuthOrder(User::factory()->create());

    $payment = app(ActionDispatcher::class)
        ->as(Actor::system('commerce:test'))
        ->dispatch(StartDeferredSettlement::class, $account, $order, null);

    expect($payment->provider)->toBe('on_site')->and($payment->status)->toBe(PaymentStatus::Pending);
});

it('refuses the payer a settlement account of another brand', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $order = buyerAuthOrder($payer);
    $foreign = buyerAuthInOtherBrand(fn (): SettlementAccount => SettlementAccount::factory()->bankTransfer()->create());

    $this->actingAs($payer);

    expect(fn () => app(ActionDispatcher::class)->dispatch(StartDeferredSettlement::class, $foreign, $order, null))
        ->toThrow(AuthorizationDenied::class);
    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
});

// --- StartOrderPayment -------------------------------------------------------

it('refuses StartOrderPayment to anyone but the order\'s payer, audited', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = buyerAuthOrder(User::factory()->create());

    commerceAssertDenied(StartOrderPayment::class, $order, $account);

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
});

it('lets the payer start an offered deferred account and sends them to their order', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $payer = User::factory()->create();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = buyerAuthOrder($payer);

    $this->actingAs($payer);

    $redirect = app(ActionDispatcher::class)->dispatch(StartOrderPayment::class, $order, $account);

    $payment = Payment::query()->where('order_id', $order->id)->sole();

    expect($redirect->paymentId)->toBe($payment->id)
        ->and($redirect->url)->toBe(route('commerce.mine.show', ['order' => $order->id]))
        ->and($payment->provider)->toBe('bank_transfer');
});

it('lets a system actor start a payment on a buyer\'s order', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $account = SettlementAccount::factory()->onSite()->create();
    $order = buyerAuthOrder(User::factory()->create());

    $redirect = app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->dispatch(StartOrderPayment::class, $order, $account);

    expect($redirect->url)->toBe(route('commerce.mine.show', ['order' => $order->id]));
});

it('refuses the payer a settlement account of another brand on StartOrderPayment', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $order = buyerAuthOrder($payer);
    $foreign = buyerAuthInOtherBrand(fn (): SettlementAccount => SettlementAccount::factory()->bankTransfer()->create());

    $this->actingAs($payer);

    expect(fn () => app(ActionDispatcher::class)->dispatch(StartOrderPayment::class, $order, $foreign))
        ->toThrow(AuthorizationDenied::class);
});

it('answers an account the brand does not offer with the account validation error', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $disconnected = SettlementAccount::factory()->bankTransfer()->disconnected()->create();
    $order = buyerAuthOrder($payer);

    $this->actingAs($payer);

    expect(fn () => app(ActionDispatcher::class)->dispatch(StartOrderPayment::class, $order, $disconnected))
        ->toThrow(ValidationException::class);
    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
});

it('answers an order that stopped awaiting payment with the account validation error', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $account = SettlementAccount::factory()->bankTransfer()->create();
    $order = buyerAuthOrder($payer);
    $order->forceFill(['status' => OrderStatus::Cancelled])->save();

    $this->actingAs($payer);

    try {
        app(ActionDispatcher::class)->dispatch(StartOrderPayment::class, $order->fresh(), $account);
        $this->fail('The start of a cancelled order must be refused.');
    } catch (ValidationException $exception) {
        expect($exception->errors())->toBe(['account' => [__('This order is no longer awaiting payment.')]]);
    }

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
});

/**
 * The actor `ActorContext` names at the moment a `Payment` row is created —
 * i.e. inside the nested `StartDeferredSettlement` run — observed without
 * touching production code.
 */
function buyerAuthActorAtPaymentCreation(Closure $run): ?Actor
{
    $seen = null;
    $event = 'eloquent.creating: '.Payment::class;

    Event::listen($event, function () use (&$seen): void {
        $seen = app(ActorContext::class)->current();
    });

    try {
        $run();
    } finally {
        Event::forget($event);
    }

    return $seen;
}

it('runs the nested deferred start as the payer who dispatched StartOrderPayment', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $payer = User::factory()->create();
    $account = SettlementAccount::factory()->bankTransfer(10)->create();
    $order = buyerAuthOrder($payer);

    $this->actingAs($payer);

    $actor = buyerAuthActorAtPaymentCreation(
        fn () => app(ActionDispatcher::class)->dispatch(StartOrderPayment::class, $order, $account),
    );

    expect($actor)->not->toBeNull()
        ->and($actor->type)->toBe(ActorType::User)
        ->and($actor->id)->toBe((string) $payer->getKey());
});

it('falls back to the commerce:deferred-start system actor when no Action is running', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    $account = SettlementAccount::factory()->onSite()->create();
    $order = buyerAuthOrder(User::factory()->create());

    $actor = buyerAuthActorAtPaymentCreation(
        fn () => app(OnSiteSettlementAdapter::class)->startSettlement($account, $order),
    );

    expect($actor)->not->toBeNull()
        ->and($actor->type)->toBe(ActorType::System)
        ->and($actor->id)->toBe('commerce:deferred-start');
});

it('reads no payments when MyOrderPaymentsQuery gets no order', function (): void {
    $this->withBrand();
    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(MyOrderPaymentsQuery::class)->count())->toBe(0);
});

// --- Queries: another payer's (or another brand's) row is absent -------------

it('reads only the signed-in payer\'s orders on this brand through MyOrdersQuery', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = buyerAuthOrder($me);
    buyerAuthOrder(User::factory()->create());
    Order::factory()->create(); // names no payer
    buyerAuthInOtherBrand(fn (): Order => Order::factory()->forPayer($me->getKey())->create());

    $this->actingAs($me);

    expect(app(ActionDispatcher::class)->query(MyOrdersQuery::class)->pluck('id')->all())->toBe([$mine->getKey()]);
});

it('reads nothing through the buyer Queries as a system actor, and refuses a guest', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $order = buyerAuthOrder($me);
    buyerAuthArchivedInvoice($order);

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    expect($system->query(MyOrdersQuery::class)->count())->toBe(0)
        ->and($system->query(MyInvoicesQuery::class)->count())->toBe(0)
        ->and($system->query(MyCreditNotesQuery::class)->count())->toBe(0)
        ->and($system->query(MyOrderPaymentsQuery::class, $order)->count())->toBe(0);

    expect(fn () => app(ActionDispatcher::class)->query(MyOrdersQuery::class))->toThrow(MissingActor::class);
});

it('finds one order through MyOrderQuery only for its payer, with its lines', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = buyerAuthOrder($me);
    $theirs = buyerAuthOrder(User::factory()->create());

    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    $found = $dispatcher->query(MyOrderQuery::class, $mine->getKey())->first();

    expect($found?->getKey())->toBe($mine->getKey())
        ->and($found->relationLoaded('lines'))->toBeTrue()
        ->and($dispatcher->query(MyOrderQuery::class, $theirs->getKey())->first())->toBeNull()
        ->and($dispatcher->query(MyOrderQuery::class, (string) Str::ulid())->first())->toBeNull();
});

it('finds the payer\'s own newest order of a registration, never somebody else\'s', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $registrationId = (string) Str::ulid();
    buyerAuthOrder($me, $registrationId);
    $newest = buyerAuthOrder($me, $registrationId);
    $strangersRegistration = (string) Str::ulid();
    buyerAuthOrder(User::factory()->create(), $strangersRegistration);

    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MyRegistrationOrderQuery::class, $registrationId)->first()?->getKey())->toBe($newest->getKey())
        ->and($dispatcher->query(MyRegistrationOrderQuery::class, $strangersRegistration)->first())->toBeNull();
});

it('lists the orders of a registration that are not the actor\'s, or name nobody', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $registrationId = (string) Str::ulid();
    buyerAuthOrder($me, $registrationId);

    $strangersRegistration = (string) Str::ulid();
    $strangers = buyerAuthOrder(User::factory()->create(), $strangersRegistration);

    $unclaimedRegistration = (string) Str::ulid();
    $unclaimed = Order::factory()->settles('registration', $unclaimedRegistration)->create();

    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(OthersRegistrationOrdersQuery::class, $registrationId)->exists())->toBeFalse()
        ->and($dispatcher->query(OthersRegistrationOrdersQuery::class, $strangersRegistration)->pluck('id')->all())->toBe([$strangers->getKey()])
        ->and($dispatcher->query(OthersRegistrationOrdersQuery::class, $unclaimedRegistration)->pluck('id')->all())->toBe([$unclaimed->getKey()])
        ->and($dispatcher->query(OthersRegistrationOrdersQuery::class, (string) Str::ulid())->exists())->toBeFalse();
});

it('reads the payments of an order through MyOrderPaymentsQuery only for its payer', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = buyerAuthOrder($me);
    $theirs = buyerAuthOrder(User::factory()->create());
    $payment = Payment::factory()->create(['order_id' => $mine->id, 'status' => PaymentStatus::Pending, 'amount' => '119.00', 'currency' => 'EUR']);
    Payment::factory()->create(['order_id' => $theirs->id, 'status' => PaymentStatus::Pending, 'amount' => '119.00', 'currency' => 'EUR']);

    $this->actingAs($me);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(MyOrderPaymentsQuery::class, $mine)->pluck('id')->all())->toBe([$payment->getKey()])
        ->and($dispatcher->query(MyOrderPaymentsQuery::class, $theirs)->count())->toBe(0);
});

it('reads only the invoices of the payer\'s own orders through MyInvoicesQuery', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = buyerAuthArchivedInvoice(buyerAuthOrder($me));
    Invoice::factory()->create(['order_id' => buyerAuthOrder(User::factory()->create())->getKey()]);
    Invoice::factory()->create(['order_id' => Order::factory()->create()->getKey()]); // order names no payer

    $this->actingAs($me);

    expect(app(ActionDispatcher::class)->query(MyInvoicesQuery::class)->pluck('id')->all())->toBe([$mine->getKey()]);
});

it('reads only the credit notes of the payer\'s own orders through MyCreditNotesQuery', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $mine = buyerAuthCreditNote(buyerAuthOrder($me));
    buyerAuthCreditNote(buyerAuthOrder(User::factory()->create()));
    buyerAuthCreditNote(Order::factory()->create()); // order names no payer

    $this->actingAs($me);

    expect(app(ActionDispatcher::class)->query(MyCreditNotesQuery::class)->pluck('id')->all())->toBe([$mine->getKey()]);
});

it('shows only this brand\'s published products through PublishedProductsQuery, to a visitor and to a person', function (): void {
    $brand = $this->withBrand();
    Product::factory()->published()->create(['name' => 'Event T-Shirt']);
    Product::factory()->create(['name' => 'Unreleased Hoodie']);
    Product::factory()->create(['name' => 'Later Cap', 'published_at' => now()->addDay()]);
    $other = buyerAuthInOtherBrand(fn (): Product => Product::factory()->published()->create(['name' => 'Someone Else\'s Mug']));

    $visitor = app(ActionDispatcher::class)->as(Actor::system('commerce:public'));

    expect($visitor->query(PublishedProductsQuery::class, $brand->getKey())->pluck('name')->all())->toBe(['Event T-Shirt'])
        // The rule is the Query's own: another brand's id, on this brand's host, reads nothing.
        ->and($visitor->query(PublishedProductsQuery::class, $other->brand_id)->count())->toBe(0);

    $this->actingAs(User::factory()->create());

    expect(app(ActionDispatcher::class)->query(PublishedProductsQuery::class, $brand->getKey())->pluck('name')->all())->toBe(['Event T-Shirt']);
});

// --- §5.1: the buyer invoice PDF is payer-scoped -----------------------------

it('lets the payer download their invoice through the signed link', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $invoice = buyerAuthArchivedInvoice(buyerAuthOrder($payer));

    $this->actingAs($payer)
        ->get(buyerAuthInvoiceUrl($invoice))
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=KVX-2026-00077.pdf');
});

it('answers 404 to anyone but the payer who follows a forwarded signed invoice link (§5.1)', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $invoice = buyerAuthArchivedInvoice(buyerAuthOrder($payer));
    $url = buyerAuthInvoiceUrl($invoice);

    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();
    $this->actingAs($payer)->get($url)->assertOk();
});

it('answers 404 to everyone for the invoice of an order that names no payer', function (): void {
    $this->withBrand();
    $invoice = buyerAuthArchivedInvoice(Order::factory()->paid()->create());

    $this->actingAs(User::factory()->create())->get(buyerAuthInvoiceUrl($invoice))->assertNotFound();
});

it('still refuses an unsigned invoice link before anything else, even to the payer', function (): void {
    $this->withBrand();
    $payer = User::factory()->create();
    $invoice = buyerAuthArchivedInvoice(buyerAuthOrder($payer));

    $this->actingAs($payer)->get('/my/invoices/'.$invoice->getKey().'/document')->assertForbidden();
});

it('answers 404 on the pay page when somebody else holds a newer order of the registration than the payer', function (): void {
    $this->withBrand();
    $me = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $mine = buyerAuthOrder($me, $registrationId);
    $mine->forceFill(['created_at' => now()->subHour()])->save();
    $theirs = buyerAuthOrder(User::factory()->create(), $registrationId);
    $theirs->forceFill(['created_at' => now()])->save();

    $this->actingAs($me)
        ->get('/pay/registration/'.$registrationId)
        ->assertNotFound();
});
