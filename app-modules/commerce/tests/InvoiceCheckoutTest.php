<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\ExpireCarts;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\RaiseDunningLevel;
use Konventix\Commerce\Actions\StartInvoiceSettlement;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Events\OrderLineSettlementDeferred;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\InvoiceRoute;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\PaymentWindow;
use Konventix\Commerce\Targets\SettlementProviderTargetProvider;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyBinding;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PaymentStatus as RegistrationPaymentStatus;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;

/**
 * Invoice chosen at checkout (#619, ADR-0091 point 2, D-COM-36, design §6):
 * one of the methods step one offers where every line lists it, invoice
 * last; choosing it asks for the full billing address whatever the total;
 * the order is placed with no payment row and a Rechnung due after the
 * shortest terms of its lines, mailed as an invoice type's is; the deferred
 * events carry `provider = invoice` and no account; neither the cart sweep
 * nor a payment window touches the order, the dunning ladder does; texts
 * bound to `settlement_provider = invoice` apply on step two only for it.
 * The pay page of an existing cart order offers it the same way.
 *
 * Helper names prefixed `invoiceCheckout*`: Pest helpers are process-global.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-11-02 10:00:00'));
    Storage::fake('invoices');
});

/**
 * A brand that takes card payments (Stripe), and the payer's open cart.
 *
 * @return array{0: User, 1: Cart, 2: SettlementAccount}
 */
function invoiceCheckoutCart(): array
{
    $brand = paidInvoiceBrand();
    $buyer = User::factory()->create(['name' => 'Ada Lovelace']);

    return [$buyer, app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey()), cartCheckoutAccount()];
}

/**
 * A registration line whose type lists `$methods` and declares `$termsDays`.
 *
 * @param  list<string>|null  $methods
 */
function invoiceCheckoutTicket(Cart $cart, string $label, ?array $methods = ['stripe', 'invoice'], int $termsDays = 14, ?string $default = null, ?string $refId = null): CartLine
{
    return CartLine::factory()->forCart($cart)->registration()->create([
        'label' => $label,
        'ref_id' => $refId ?? (string) Str::ulid(),
        'unit_amount_net' => '50.00',
        'position' => CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->count(),
        'payment_methods' => $methods,
        'default_payment_method' => $default,
        'terms_days' => $termsDays,
    ]);
}

/**
 * Step one's fields for an invoice: the full address and the two optional ones.
 *
 * @param  array<string, string|null>  $overrides
 * @return array<string, string|null>
 */
function invoiceCheckoutAddress(array $overrides = []): array
{
    return [
        'account' => InvoiceRoute::KEY,
        'billingOrganizationName' => 'SXLAN e.V.',
        'billingAddressLine' => 'Hauptstraße 1',
        'billingPostalCode' => '24937',
        'billingCity' => 'Flensburg',
        'billingCountryCode' => 'DE',
        'billingVatId' => 'DE123456789',
        ...$overrides,
    ];
}

function invoiceCheckoutParty(User $buyer): BillingPartyData
{
    return BillingPartyData::ofAccount($buyer->name, $buyer->email, 'Hauptstraße 1', '24937', 'Flensburg', 'DE');
}

/** Places the cart's order by invoice through the Action, the way the checkout does. */
function invoiceCheckoutPlace(Cart $cart, User $buyer, ?BillingPartyData $party = null): Order
{
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), new InvoiceRoute, cartCheckoutReturnUrl(), $party ?? invoiceCheckoutParty($buyer));

    return Order::query()->where('settles_type', 'cart')->sole();
}

it('offers invoice last where every line lists it, named with the shortest terms, and ticks a type default of invoice', function (): void {
    [$buyer, $cart, $stripe] = invoiceCheckoutCart();

    invoiceCheckoutTicket($cart, 'Exhibitor package', termsDays: 30, default: 'invoice');
    invoiceCheckoutTicket($cart, 'Booth crew pass', termsDays: 14, default: 'invoice');

    expect(app(OfferedSettlementAccounts::class)->offersInvoiceForCart($cart))->toBeTrue();

    $this->actingAs($buyer)->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 2)
            ->where('cart.accounts.0.id', $stripe->id)
            ->where('cart.accounts.1.id', 'invoice')
            ->where('cart.accounts.1.provider', 'invoice')
            ->where('cart.accounts.1.label', 'Invoice (payable within 14 days)')
            ->where('cart.defaultChoice', 'invoice')
            ->where('cart.paymentMethodsProblem', null));
});

it('never offers invoice beside a line that does not list it: a product, a type without it, a type without a list', function (): void {
    [$buyer, $cart] = invoiceCheckoutCart();

    invoiceCheckoutTicket($cart, 'Exhibitor package');
    invoiceCheckoutTicket($cart, 'Weekend pass', ['stripe']);

    expect(app(OfferedSettlementAccounts::class)->offersInvoiceForCart($cart))->toBeFalse();

    $drinks = app(OpenCart::class)->handle($cart->brand_id, User::factory()->create()->getKey());
    invoiceCheckoutTicket($drinks, 'Exhibitor package');
    $product = Product::factory()->published()->create(['name' => 'Getränke', 'unit_amount_net' => '2.00']);
    app(AddProductToCart::class)->handle($drinks, ProductVariant::factory()->for($product, 'product')->withCapacity(20)->create(['label' => null]), 1);

    $unlisted = app(OpenCart::class)->handle($cart->brand_id, User::factory()->create()->getKey());
    invoiceCheckoutTicket($unlisted, 'Day pass', null);

    expect(app(OfferedSettlementAccounts::class)->offersInvoiceForCart($drinks))->toBeFalse()
        ->and(app(OfferedSettlementAccounts::class)->offersInvoiceForCart($unlisted))->toBeFalse();

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.accounts.0.provider', 'stripe'));

    // And a posted invoice is refused like any key that is not on offer.
    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress())->assertSessionHasErrors('account');
});

it('offers invoice alone to a brand without an account, where the lines allow it', function (): void {
    $brand = paidInvoiceBrand();
    $buyer = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.accounts.0.id', 'invoice')
            ->where('cart.defaultChoice', 'invoice')
            ->where('cart.paymentMethodsProblem', null));
});

it('asks for the full billing address when invoice is chosen, whatever the total', function (): void {
    [$buyer, $cart] = invoiceCheckoutCart();

    // €59.50: far below the §33 UStDV ceiling, where a card needs no address.
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $message = 'Paying by invoice needs your full billing address.';

    $this->actingAs($buyer)
        ->post('/cart/choose', ['account' => 'invoice', 'billingCountryCode' => 'DE'])
        ->assertSessionHasErrors([
            'billingAddressLine' => $message,
            'billingPostalCode' => $message,
            'billingCity' => $message,
        ])
        ->assertSessionDoesntHaveErrors(['account', 'billingCountryCode']);

    $this->actingAs($buyer)->get('/cart/confirm')->assertRedirect('/cart');

    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress())->assertRedirect('/cart/confirm');

    $this->actingAs($buyer)->get('/cart/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->where('account.id', 'invoice')
            ->where('account.provider', 'invoice')
            ->where('account.label', 'Invoice (payable within 14 days)')
            ->where('zeroTotal', false));
});

it('places the order with a Rechnung due after the shortest terms, no payment row, and the deferred events without an account', function (): void {
    Event::fake([OrderSettlementDeferred::class, OrderLineSettlementDeferred::class]);
    [$buyer, $cart] = invoiceCheckoutCart();

    $exhibitor = invoiceCheckoutTicket($cart, 'Exhibitor package', termsDays: 30);
    $crew = invoiceCheckoutTicket($cart, 'Booth crew pass', termsDays: 14);

    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress())->assertRedirect('/cart/confirm');

    $response = $this->actingAs($buyer)->post('/cart/checkout', ['account' => 'invoice']);

    $order = Order::query()->where('settles_type', 'cart')->sole();
    $invoice = Invoice::query()->where('order_id', $order->getKey())->sole();

    // The payer lands on the order's own page, not on a provider's.
    expect($response->headers->get('X-Inertia-Location') ?? $response->headers->get('Location'))->toContain('/my/orders/'.$order->getKey());

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and(Payment::query()->where('order_id', $order->getKey())->count())->toBe(0)
        ->and($order->settlement_due_on)->toBeNull()
        ->and($invoice->due_on->toDateString())->toBe('2026-11-16')
        ->and($invoice->isPaid())->toBeFalse()
        ->and($invoice->billing_party->organizationName)->toBe('SXLAN e.V.')
        ->and($invoice->billing_party->recipientName)->toBe('Ada Lovelace')
        ->and($invoice->billing_party->addressLine)->toBe('Hauptstraße 1')
        ->and($invoice->billing_party->vatId)->toBe('DE123456789')
        ->and($invoice->document_path)->not->toBeNull()
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut)
        ->and(app(PaymentWindow::class)->policyFor($order)->route)->toBe('invoice')
        ->and(app(PaymentWindow::class)->endsFor($order))->toBeNull();

    Event::assertDispatchedTimes(OrderSettlementDeferred::class, 1);
    Event::assertDispatched(OrderSettlementDeferred::class, fn (OrderSettlementDeferred $event): bool => $event->orderId === $order->getKey()
        && $event->provider === 'invoice'
        && $event->settlementAccountId === null
        && $event->dueOn === '2026-11-16');

    Event::assertDispatchedTimes(OrderLineSettlementDeferred::class, 2);

    foreach ([$exhibitor, $crew] as $line) {
        Event::assertDispatched(OrderLineSettlementDeferred::class, fn (OrderLineSettlementDeferred $event): bool => $event->refId === $line->ref_id
            && $event->provider === 'invoice'
            && $event->settlementAccountId === null
            && $event->dueOn === '2026-11-16');
    }
});

it('mails the Rechnung as an invoice type does, and no order confirmation on top', function (): void {
    Queue::fake([SendQueuedMessage::class]);
    [$buyer, $cart] = invoiceCheckoutCart();
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress());
    $this->actingAs($buyer)->post('/cart/checkout', ['account' => 'invoice']);

    $sent = fn (string $key): int => Queue::pushed(SendQueuedMessage::class)
        ->filter(fn (SendQueuedMessage $job): bool => $job->message->templateKey === $key)
        ->count();

    expect($sent('commerce.invoice-issued'))->toBe(1)
        ->and($sent('commerce.order-confirmation'))->toBe(0)
        ->and($sent('commerce.order-confirmation-bank-transfer'))->toBe(0);
});

it('keeps an invoiced cart order off the checkout-grace sweep and hands the invoice to the dunning ladder', function (): void {
    [$buyer, $cart] = invoiceCheckoutCart();
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $order = invoiceCheckoutPlace($cart, $buyer);
    $system = app(ActionDispatcher::class)->as(Actor::system('commerce:test'));

    // Long past the sixty-minute checkout grace.
    $this->travel(3)->hours();
    $system->dispatch(ExpireCarts::class);

    expect($order->fresh()->status)->toBe(OrderStatus::Pending)
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut)
        ->and(Order::query()->onTheClock()->whereKey($order->getKey())->exists())->toBeFalse();

    // Eight days past the due date: the first dunning level, never a cancellation.
    $this->travelTo(Carbon::parse('2026-11-24 10:00:00'));
    $system->dispatch(RaiseDunningLevel::class);
    $system->dispatch(ExpireCarts::class);

    $invoice = Invoice::query()->where('order_id', $order->getKey())->sole();

    expect($invoice->overdue_at)->not->toBeNull()
        ->and($invoice->dunning_level)->toBe(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::Pending);
});

it('refuses the invoice route at the Action for a cart some line of which does not allow it, before an order exists', function (): void {
    [$buyer, $cart] = invoiceCheckoutCart();
    invoiceCheckoutTicket($cart, 'Exhibitor package');
    invoiceCheckoutTicket($cart, 'Weekend pass', ['stripe']);

    expect(fn () => invoiceCheckoutPlace($cart, $buyer))->toThrow(CartCheckoutRefusedException::class)
        ->and(Order::query()->count())->toBe(0)
        ->and(Invoice::query()->count())->toBe(0);
});

it('refuses the invoice route at the Action without a full address, and places nothing', function (): void {
    [$buyer, $cart] = invoiceCheckoutCart();
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $refused = fn () => invoiceCheckoutPlace($cart, $buyer, cartCheckoutBillingParty($buyer));

    expect($refused)->toThrow(ValidationException::class, 'Paying by invoice needs your full billing address.')
        ->and(Order::query()->count())->toBe(0)
        ->and($cart->fresh()->status)->toBe(CartStatus::Open);
});

it('issues one Rechnung and announces once when the checkout is retried', function (): void {
    Event::fake([OrderSettlementDeferred::class]);
    [$buyer, $cart] = invoiceCheckoutCart();
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $order = invoiceCheckoutPlace($cart, $buyer);
    invoiceCheckoutPlace($cart, $buyer);

    expect(Order::query()->count())->toBe(1)
        ->and(Invoice::query()->where('order_id', $order->getKey())->count())->toBe(1);

    Event::assertDispatchedTimes(OrderSettlementDeferred::class, 1);
});

it('resolves texts bound to the invoice on step two only when invoice was chosen', function (): void {
    [$buyer, $cart, $stripe] = invoiceCheckoutCart();
    invoiceCheckoutTicket($cart, 'Exhibitor package');

    $terms = Policy::factory()->create(['slug' => 'payment-terms', 'name' => 'Payment terms']);
    PolicyVersion::factory()->for($terms)->published()->create(['requires_consent' => true]);
    PolicyBinding::factory()->for($terms, 'policy')->toSettlementProvider('invoice')->create();

    $urls = fn (AssertableInertia $page): array => collect($page->toArray()['props']['consentSlots'][0]['props']['policies'] ?? [])
        ->pluck('url')
        ->all();

    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress());
    $this->actingAs($buyer)->get('/cart/confirm')
        ->assertInertia(fn (AssertableInertia $page) => expect($urls($page))->toContain('/policies/payment-terms'));

    $this->actingAs($buyer)->post('/cart/choose', ['account' => $stripe->id]);
    $this->actingAs($buyer)->get('/cart/confirm')
        ->assertInertia(fn (AssertableInertia $page) => expect($urls($page))->not->toContain('/policies/payment-terms'));
});

it('lists invoice among the providers a text can be bound to', function (): void {
    $brand = paidInvoiceBrand();
    $targets = app(SettlementProviderTargetProvider::class);

    $invoice = collect($targets->optionsFor($brand->getKey()))->firstWhere('id', 'invoice');

    expect($invoice?->label)->toBe('Invoice')
        ->and($targets->labelFor('settlement_provider', 'invoice'))->toBe('Invoice')
        ->and($targets->labelFor('settlement_provider', 'bogus'))->toBeNull();
});

/**
 * A pending cart order of the payer's whose lines list `$methods`, with its
 * checkout hold still running, as `PlaceOrderFromCart` leaves it after a
 * hosted payment that failed.
 *
 * @param  list<string>|null  $methods
 */
function invoiceCheckoutOrder(User $payer, ?array $methods = ['stripe', 'invoice'], int $holdMinutes = 30): Order
{
    $order = Order::factory()->settles('cart', (string) Str::ulid())->forPayer($payer->getKey())->create([
        'status' => OrderStatus::Pending,
        'total_net' => '50.00',
        'total_tax' => '9.50',
        'total_gross' => '59.50',
        'currency' => 'EUR',
        'billing_party' => BillingPartyData::ofAccount($payer->name, $payer->email),
    ]);

    OrderLine::factory()->forOrder($order)->create([
        'position' => 1,
        'label' => 'Exhibitor package',
        'settles_kind' => 'registration',
        'settles_ref' => (string) Str::ulid(),
        'line_gross' => '59.50',
        'payment_methods' => $methods,
        'terms_days' => 21,
    ]);

    Cart::factory()->create([
        'payer_user_id' => $payer->getKey(),
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => $order->getKey(),
        'expires_at' => now()->addMinutes($holdMinutes),
    ]);

    return $order->fresh();
}

it('offers invoice on the pay page of a cart order whose lines allow it, and starts it with the address typed there', function (): void {
    paidInvoiceBrand();
    cartCheckoutAccount();
    $payer = User::factory()->create(['name' => 'Ada Lovelace']);
    $order = invoiceCheckoutOrder($payer);

    // One account and the invoice: step one stays, the address is asked there.
    $this->actingAs($payer)->get("/pay/order/{$order->id}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Order')
            ->has('accounts', 2)
            ->where('accounts.1.id', 'invoice')
            ->where('accounts.1.label', 'Invoice (payable within 21 days)'));

    $this->actingAs($payer)
        ->post("/pay/order/{$order->id}/choose", ['account' => 'invoice'])
        ->assertSessionHasErrors(['billingAddressLine', 'billingPostalCode', 'billingCity', 'billingCountryCode']);

    $this->actingAs($payer)
        ->post("/pay/order/{$order->id}/choose", invoiceCheckoutAddress())
        ->assertRedirect("/pay/order/{$order->id}/confirm");

    $this->actingAs($payer)->get("/pay/order/{$order->id}/confirm")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Confirm')
            ->where('account.id', 'invoice')
            ->where('singleAccount', false));

    $this->actingAs($payer)->post("/pay/order/{$order->id}/start", ['account' => 'invoice'])
        ->assertRedirect();

    $invoice = Invoice::query()->where('order_id', $order->id)->sole();

    expect($invoice->due_on->toDateString())->toBe('2026-11-23')
        ->and($order->fresh()->billing_party->addressLine)->toBe('Hauptstraße 1')
        ->and($order->fresh()->billing_party->organizationName)->toBe('SXLAN e.V.')
        ->and($order->fresh()->billing_party->email)->toBe($payer->email)
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(0);

    // Invoiced, the order offers invoice no more.
    expect(app(OfferedSettlementAccounts::class)->offersInvoiceForOrder($order->fresh()))->toBeFalse();
});

it('keeps an invoiced cart order payable online on its pay page once the hold is gone', function (): void {
    paidInvoiceBrand();
    cartCheckoutAccount();
    $payer = User::factory()->create();
    $order = invoiceCheckoutOrder($payer);

    app(ActionDispatcher::class)->as(Actor::system('commerce:test'))->dispatch(
        StartInvoiceSettlement::class,
        $order,
        invoiceCheckoutParty($payer),
    );

    // The checkout hold is long gone; the Rechnung's terms bind the order.
    $this->travel(2)->hours();

    // Payable: with the card as the only method left, step one is skipped
    // as for any single account — where a lapsed hold would have refused.
    $this->actingAs($payer)->get("/pay/order/{$order->id}")
        ->assertRedirect("/pay/order/{$order->id}/confirm");

    $this->actingAs($payer)->get("/pay/order/{$order->id}/confirm")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Confirm')
            ->where('account.provider', 'stripe')
            ->where('holdUntil', null));
});

it('never offers invoice on a direct registration order, the invoice type\'s own path', function (): void {
    paidInvoiceBrand();
    $payer = User::factory()->create();
    $order = invoiceCheckoutOrder($payer);
    $order->forceFill(['settles_type' => 'registration'])->save();

    expect(app(OfferedSettlementAccounts::class)->offersInvoiceForOrder($order->fresh()))->toBeFalse();
});

/**
 * A submitted, unpaid registration of a type that lets its buyer choose card
 * or invoice, with one admission — and its line in the registrant's cart,
 * the snapshot `PlaceRegistrationLineInCart` writes.
 *
 * @return array{0: Registration, 1: Cart}
 */
function invoiceCheckoutRegistration(Brand $brand, User $registrant, ConfirmationGate $gate): array
{
    $type = RegistrationType::factory()
        ->settlement(RegistrationSettlement::Instant)
        ->paymentMethods(['stripe', 'invoice'])
        ->confirmationGate($gate)
        ->priced()
        ->withGrants([new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)])
        ->create(['event_id' => (string) Str::ulid()]);

    $registration = Registration::factory()->forType($type)->forRegistrant((string) $registrant->getKey())->create([
        'status' => $gate === ConfirmationGate::OnSubmit ? RegistrationStatus::Confirmed : RegistrationStatus::Submitted,
        'payment_status' => RegistrationPaymentStatus::Pending,
        'cart_hold_expires_at' => now()->addMinutes(20),
    ]);

    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $registrant->getKey());
    invoiceCheckoutTicket($cart, 'Exhibitor package', refId: $registration->id);

    return [$registration, $cart];
}

it('takes an invoice from the cart through the Rechnung to a booked payment that confirms an on-payment registration', function (): void {
    $brand = $this->withBrand();
    cartCheckoutAccount();
    $buyer = User::factory()->create();
    [$registration, $cart] = invoiceCheckoutRegistration($brand, $buyer, ConfirmationGate::OnPayment);

    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress())->assertRedirect('/cart/confirm');
    $this->actingAs($buyer)->post('/cart/checkout', ['account' => 'invoice'])->assertRedirect();

    $order = Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();
    $registration->refresh();

    // Waiting under the type's gate: the deferral is recorded, no ticket yet.
    expect($registration->settlement_deferred_via)->toBe('invoice')
        ->and($registration->status)->toBe(RegistrationStatus::Submitted)
        ->and($registration->payment_status)->toBe(RegistrationPaymentStatus::Pending)
        ->and($registration->cart_hold_expires_at)->toBeNull()
        ->and(Admission::withoutBrandScope()->where('registration_id', $registration->id)->count())->toBe(0);

    commerceBookPayment($order);

    $registration->refresh();
    $invoice = Invoice::query()->where('order_id', $order->getKey())->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($invoice->isPaid())->toBeTrue()
        ->and(Invoice::query()->where('order_id', $order->getKey())->count())->toBe(1)
        ->and($registration->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->payment_status)->toBe(RegistrationPaymentStatus::Paid)
        ->and(Admission::withoutBrandScope()->where('registration_id', $registration->id)->count())->toBe(1);
});

it('leaves an on-submit registration confirmed when its invoice is chosen', function (): void {
    $brand = $this->withBrand();
    cartCheckoutAccount();
    $buyer = User::factory()->create();
    [$registration] = invoiceCheckoutRegistration($brand, $buyer, ConfirmationGate::OnSubmit);

    $this->actingAs($buyer)->post('/cart/choose', invoiceCheckoutAddress());
    $this->actingAs($buyer)->post('/cart/checkout', ['account' => 'invoice'])->assertRedirect();

    $registration->refresh();

    expect($registration->status)->toBe(RegistrationStatus::Confirmed)
        ->and($registration->settlement_deferred_via)->toBe('invoice')
        ->and($registration->payment_status)->toBe(RegistrationPaymentStatus::Pending);
});
