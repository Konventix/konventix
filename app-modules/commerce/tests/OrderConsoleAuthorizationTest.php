<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Konventix\Commerce\Actions\AddBillingAddressToOrder;
use Konventix\Commerce\Actions\BookPayment;
use Konventix\Commerce\Actions\CancelOrderForUnpaidReversal;
use Konventix\Commerce\Actions\RefundOrder;
use Konventix\Commerce\Data\AddOrderBillingAddressData;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentMethod;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Events\OrderCancelled;
use Konventix\Commerce\Events\OrderPaid;
use Konventix\Commerce\Events\OrderRefunded;
use Konventix\Commerce\Models\CreditNote;
use Konventix\Commerce\Models\CreditNoteLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\PaymentReversal;
use Konventix\Commerce\Queries\CreditNotesQuery;
use Konventix\Commerce\Queries\InvoicesQuery;
use Konventix\Commerce\Queries\OrderCreditedLinesQuery;
use Konventix\Commerce\Queries\OrderCreditNotesQuery;
use Konventix\Commerce\Queries\OrderInvoicesQuery;
use Konventix\Commerce\Queries\OrderLinesQuery;
use Konventix\Commerce\Queries\OrderPaymentsQuery;
use Konventix\Commerce\Queries\OrderReversalsQuery;
use Konventix\Commerce\Queries\OrdersQuery;
use Konventix\Commerce\Queries\OrdersToBookQuery;
use Konventix\Commerce\Queries\OrdersToInvoiceQuery;
use Konventix\Commerce\Queries\OrdersToRefundQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\ConsoleScope;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0015 for the orders console (spec §3.1, Part D): one denial test per
 * Action — refused without the capability, audited, nothing written — one
 * allow test per Action through the dispatcher inside a resolved console
 * scope, the row half, and the Queries (a row of another brand is absent).
 * The console behaviour itself stays pinned by OrderAdminTest,
 * RefundAndCreditNoteTest, InvoiceDocumentTest and CreditNoteDocumentTest.
 *
 * Helpers are prefixed `orderConsole`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function orderConsoleBrand(Operator $operator): Brand
{
    $brand = Brand::factory()->create(['operator_id' => $operator->getKey()]);

    test()->withBrand($brand);

    return $brand;
}

function orderConsoleForeignBrand(): Brand
{
    return Brand::factory()->create(['operator_id' => Operator::factory()->create()->getKey()]);
}

/**
 * What the console middleware does for a request: the operator's team for
 * the permission lookup, the person signed in, the console scope resolved.
 */
function orderConsoleSignIn(Operator $operator, User $admin, bool $resolveScope = true): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($admin->fresh());

    if ($resolveScope) {
        app(ConsoleScope::class)->resolve($operator, $admin);
    }
}

function orderConsoleAddress(): AddOrderBillingAddressData
{
    return new AddOrderBillingAddressData(
        organizationName: null,
        recipientName: 'Erika Musterfrau',
        addressLine: 'Hauptstraße 1',
        postalCode: '10115',
        city: 'Berlin',
        countryCode: 'DE',
        vatId: null,
    );
}

/**
 * An order of `$brand` with one of everything the order page lists.
 *
 * @return array{order: Order, line: OrderLine, invoice: Invoice, payment: Payment, reversal: PaymentReversal, note: CreditNote, noteLine: CreditNoteLine}
 */
function orderConsoleSeed(Brand $brand): array
{
    test()->withBrand($brand);

    $order = Order::factory()->create();
    $line = OrderLine::factory()->forOrder($order)->create();
    $invoice = Invoice::factory()->forOrder($order)->create();
    $payment = Payment::factory()->succeeded()->create(['order_id' => $order->id]);
    $reversal = PaymentReversal::factory()->create(['order_id' => $order->id, 'payment_id' => $payment->id]);
    $note = CreditNote::factory()->create([
        'order_id' => $order->id,
        'billing_party' => $invoice->billing_party,
        'seller' => $invoice->seller,
    ]);
    $noteLine = CreditNoteLine::factory()->create(['credit_note_id' => $note->id, 'order_line_id' => $line->id]);

    return compact('order', 'line', 'invoice', 'payment', 'reversal', 'note', 'noteLine');
}

it('refuses BookPayment without the capability, audited', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);

    commerceAssertDenied(BookPayment::class, $order);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('refuses AddBillingAddressToOrder without the capability, audited', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@example.com')]);

    commerceAssertDenied(AddBillingAddressToOrder::class, $order, orderConsoleAddress());

    expect($order->refresh()->billing_party->addressLine)->toBeNull();
});

it('refuses CancelOrderForUnpaidReversal without the capability, audited', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::PaymentReversed]);

    commerceAssertDenied(CancelOrderForUnpaidReversal::class, $order, null);

    expect($order->refresh()->status)->toBe(OrderStatus::PaymentReversed);
});

it('refuses RefundOrder without the capability, audited', function (): void {
    $this->withBrand();
    $order = Order::factory()->paid()->create(['total_gross' => '119.00']);
    Invoice::factory()->create(['order_id' => $order->id]);

    commerceAssertDenied(RefundOrder::class, $order, 'customer-request');

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(CreditNote::query()->where('order_id', $order->id)->count())->toBe(0);
});

it('lets a console person book a manual payment inside a resolved scope', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.book-manual-payment']);
    orderConsoleBrand($operator);
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '297.50']);
    orderConsoleSignIn($operator, $admin);

    Event::fake([OrderPaid::class]);

    app(ActionDispatcher::class)->dispatch(BookPayment::class, $order, PaymentMethod::BankTransfer, (string) $order->total_gross, now());

    expect($order->refresh()->status)->toBe(OrderStatus::Paid);
    Event::assertDispatched(OrderPaid::class, fn (OrderPaid $event): bool => $event->orderId === $order->id);
});

it('lets a console person add a billing address inside a resolved scope', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.issue-invoices']);
    orderConsoleBrand($operator);
    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'total_gross' => '250.01',
        'billing_party' => BillingPartyData::ofAccount('Erika Musterfrau', 'erika@example.com'),
    ]);
    OrderLine::factory()->forOrder($order)->create();
    orderConsoleSignIn($operator, $admin);

    app(ActionDispatcher::class)->dispatch(AddBillingAddressToOrder::class, $order, orderConsoleAddress());

    expect($order->refresh()->billing_party->addressLine)->toBe('Hauptstraße 1')
        ->and($order->billing_party->city)->toBe('Berlin');
});

it('lets a console person cancel a reversed order inside a resolved scope', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.book-manual-payment']);
    orderConsoleBrand($operator);
    $order = Order::factory()->create(['status' => OrderStatus::PaymentReversed]);
    orderConsoleSignIn($operator, $admin);

    Event::fake([OrderCancelled::class]);

    app(ActionDispatcher::class)->dispatch(CancelOrderForUnpaidReversal::class, $order, (string) $admin->getKey());

    expect($order->refresh()->status)->toBe(OrderStatus::Cancelled);
    Event::assertDispatched(OrderCancelled::class, fn (OrderCancelled $event): bool => $event->orderId === $order->id
        && $event->cancelledByUserId === $admin->getKey());
});

it('lets a console person refund an order inside a resolved scope, with the controller\'s named arguments', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.issue-refunds']);
    orderConsoleBrand($operator);
    // No payment row: the manual adapter's refund is a no-op, as in OrderAdminTest.
    $order = Order::factory()->paid()->create(['total_gross' => '119.00']);
    Invoice::factory()->create(['order_id' => $order->id]);
    orderConsoleSignIn($operator, $admin);

    Event::fake([OrderRefunded::class]);

    app(ActionDispatcher::class)->dispatch(
        RefundOrder::class,
        order: $order,
        reasonCode: 'customer-request',
        reasonNote: 'Cancelled by phone.',
        actorUserId: (string) $admin->getKey(),
        creditLines: null,
    );

    expect($order->refresh()->status)->toBe(OrderStatus::Refunded)
        ->and(CreditNote::query()->where('order_id', $order->id)->count())->toBe(1);
    Event::assertDispatchedTimes(OrderRefunded::class, 1);
});

it('refuses a person who holds the capability when no console scope is resolved', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.book-manual-payment']);
    orderConsoleBrand($operator);
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);
    orderConsoleSignIn($operator, $admin, resolveScope: false);

    expect(fn () => app(ActionDispatcher::class)->dispatch(BookPayment::class, $order, PaymentMethod::BankTransfer, (string) $order->total_gross, now()))
        ->toThrow(AuthorizationDenied::class);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('answers 404 for an order of a brand outside the resolved scope', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.book-manual-payment']);
    orderConsoleBrand($operator);
    $foreign = orderConsoleForeignBrand();
    $this->withBrand($foreign);
    $order = Order::factory()->create(['status' => OrderStatus::Pending]);
    orderConsoleSignIn($operator, $admin);

    expect(fn () => app(ActionDispatcher::class)->dispatch(BookPayment::class, $order, PaymentMethod::BankTransfer, (string) $order->total_gross, now()))
        ->toThrow(ModelNotFoundException::class);

    expect($order->refresh()->status)->toBe(OrderStatus::Pending);
});

it('lets a system actor through the row rule', function (): void {
    $this->withBrand();
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '297.50']);

    Event::fake([OrderPaid::class]);

    app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->dispatch(BookPayment::class, $order, PaymentMethod::BankTransfer, (string) $order->total_gross, now());

    expect($order->refresh()->status)->toBe(OrderStatus::Paid);
});

it('names on every Query the capability the controller\'s gate named before', function (): void {
    expect(OrdersQuery::capability())->toBe(Permission::ViewOrders)
        ->and(OrdersToBookQuery::capability())->toBe(Permission::BookPayment)
        ->and(OrdersToInvoiceQuery::capability())->toBe(Permission::IssueInvoices)
        ->and(OrdersToRefundQuery::capability())->toBe(Permission::IssueRefunds)
        ->and(OrderInvoicesQuery::capability())->toBe(Permission::ViewOrders)
        ->and(OrderPaymentsQuery::capability())->toBe(Permission::ViewOrders)
        ->and(OrderLinesQuery::capability())->toBe(Permission::ViewOrders)
        ->and(OrderReversalsQuery::capability())->toBe(Permission::ViewOrders)
        ->and(OrderCreditNotesQuery::capability())->toBe(Permission::ViewOrders)
        ->and(OrderCreditedLinesQuery::capability())->toBe(Permission::ViewOrders)
        ->and(InvoicesQuery::capability())->toBe(Permission::ViewInvoices)
        // Spec §5.2: credit-note PDFs sit under view-invoices, like the invoices.
        ->and(CreditNotesQuery::capability())->toBe(Permission::ViewInvoices);
});

it('refuses every console Query to a person without its capability', function (): void {
    $brand = $this->withBrand();
    $this->actingAs(User::factory()->create());
    $dispatcher = app(ActionDispatcher::class);

    foreach ([
        OrdersQuery::class,
        OrdersToBookQuery::class,
        OrdersToInvoiceQuery::class,
        OrdersToRefundQuery::class,
        OrderInvoicesQuery::class,
        OrderPaymentsQuery::class,
        OrderLinesQuery::class,
        OrderReversalsQuery::class,
        OrderCreditNotesQuery::class,
        OrderCreditedLinesQuery::class,
        InvoicesQuery::class,
        CreditNotesQuery::class,
    ] as $query) {
        expect(fn () => $dispatcher->query($query, [$brand->getKey()]))->toThrow(AuthorizationDenied::class);
    }
});

it('keeps an order of another brand out of the list and out of every finder', function (): void {
    [$operator] = commerceOperator();
    $home = orderConsoleBrand($operator);
    $mine = Order::factory()->create();
    $this->withBrand(orderConsoleForeignBrand());
    Order::factory()->create();
    $this->withBrand($home);

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    foreach ([OrdersQuery::class, OrdersToBookQuery::class, OrdersToInvoiceQuery::class, OrdersToRefundQuery::class] as $query) {
        expect($system->query($query, [$home->getKey()])->pluck('id')->all())->toBe([$mine->id])
            ->and($system->query($query, [])->count())->toBe(0);
    }
});

it('keeps the rows of another brand out of every order-page and document Query', function (): void {
    [$operator] = commerceOperator();
    $home = orderConsoleBrand($operator);
    orderConsoleSeed($home);
    orderConsoleSeed(orderConsoleForeignBrand());
    $this->withBrand($home);

    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    foreach ([
        OrderInvoicesQuery::class,
        OrderPaymentsQuery::class,
        OrderLinesQuery::class,
        OrderReversalsQuery::class,
        OrderCreditNotesQuery::class,
        OrderCreditedLinesQuery::class,
        InvoicesQuery::class,
        CreditNotesQuery::class,
    ] as $query) {
        $rows = $system->query($query, [$home->getKey()])->get();

        expect($rows)->toHaveCount(1)
            ->and($rows->first()->brand_id)->toBe($home->getKey());
        expect($system->query($query, [])->count())->toBe(0);
    }
});

it('keeps a brand console user to their own brand when booking a payment (Review Focus 2)', function (): void {
    [$operator] = commerceOperator(['platform.access-admin', 'commerce.book-manual-payment']);
    $mine = Brand::factory()->for($operator)->create();
    $sibling = Brand::factory()->for($operator)->create();
    $user = brandConsoleUser($mine, ['platform.access-admin', 'commerce.book-manual-payment']);

    test()->withBrand($sibling);
    $siblingOrder = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '50.00']);
    test()->withBrand($mine);
    $order = Order::factory()->create(['status' => OrderStatus::Pending, 'total_gross' => '50.00']);

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($mine->getKey());
    $registrar->forgetCachedPermissions();
    $this->actingAs($user->fresh());
    app(ConsoleScope::class)->resolve($operator, $user);
    app(ConsoleScope::class)->activate((string) $mine->getKey());
    $dispatcher = app(ActionDispatcher::class);

    Event::fake([OrderPaid::class]);
    $dispatcher->dispatch(BookPayment::class, $order, PaymentMethod::BankTransfer, (string) $order->total_gross, now());

    expect($order->refresh()->status)->toBe(OrderStatus::Paid)
        ->and(fn () => $dispatcher->dispatch(BookPayment::class, $siblingOrder, PaymentMethod::BankTransfer, (string) $siblingOrder->total_gross, now()))->toThrow(ModelNotFoundException::class)
        ->and($siblingOrder->refresh()->status)->toBe(OrderStatus::Pending);
});

it('lists the orders of every brand of the operator and none of another operator (Review Focus 3)', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-orders']);
    orderConsoleBrand($operator);
    $firstOrder = Order::factory()->create();
    orderConsoleBrand($operator);
    $secondOrder = Order::factory()->create();
    test()->withBrand(orderConsoleForeignBrand());
    $foreignOrder = Order::factory()->create();

    $expected = collect([$firstOrder->id, $secondOrder->id])->sort()->values()->all();

    $this->actingAs($admin)
        ->get('http://admin.commerce.test/admin/orders')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/orders/Index')
            ->has('orders.data', 2)
            ->where('orders.data', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all() === $expected));

    $this->actingAs($admin)
        ->get("http://admin.commerce.test/admin/orders/{$foreignOrder->id}")
        ->assertNotFound();
});
