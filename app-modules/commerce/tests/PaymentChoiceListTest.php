<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\CommerceBrandSettings;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Pricing\PaymentMethodKeys;

/**
 * Step one of the checkout as one choice list with the default ticked
 * (ADR-0091 point 3, D-COM-37): the cart and both pay pages hand the page the
 * offer in `CONNECTABLE` order and the id of the account to tick — the lines'
 * shared type default, else the brand's, else the first offered — and the
 * choice that comes back is still checked against the offer at every step.
 *
 * Helper names prefixed `paymentChoice*` — Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function paymentChoiceBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

/**
 * Stripe and a bank transfer, in the order the brand connected them: the
 * transfer first, so the list's order is the page's doing and not the
 * database's.
 *
 * @return array{0: SettlementAccount, 1: SettlementAccount} Stripe, then the transfer
 */
function paymentChoiceAccounts(): array
{
    config()->set('services.stripe.secret', 'sk_test_choice');
    config()->set('services.stripe.webhook_secret', 'whsec_choice');

    $transfer = SettlementAccount::factory()->bankTransfer()->create(['connected_at' => now()->subMinutes(2)]);
    $stripe = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_STRIPE)->create(['connected_at' => now()->subMinute()]);

    return [$stripe, $transfer];
}

/**
 * The payer's open cart holding the lines given, each `[label, ?default]`
 * of a registration line.
 *
 * @param  list<array{0: string, 1: ?string}>  $lines
 */
function paymentChoiceCart(Brand $brand, User $payer, array $lines): Cart
{
    $cart = app(OpenCart::class)->handle($brand->getKey(), $payer->getKey());

    foreach ($lines as $position => [$label, $default]) {
        CartLine::factory()->forCart($cart)->registration()->create([
            'label' => $label,
            'unit_amount_net' => '20.00',
            'position' => $position,
            // The type allows every account and prefers one (ADR-0091): its list
            // does not narrow the offer, only its default speaks.
            'payment_methods' => $default === null ? null : PaymentMethodKeys::ACCOUNTS,
            'default_payment_method' => $default,
        ]);
    }

    return $cart->fresh();
}

/**
 * A pending cart order of the payer's, one line per default given.
 *
 * @param  list<?string>  $defaults
 */
function paymentChoiceOrder(User $payer, array $defaults): Order
{
    $order = Order::factory()->create([
        'settles_type' => 'cart',
        'status' => OrderStatus::Pending,
        'payer_user_id' => $payer->getKey(),
        'total_net' => '40.00',
        'total_tax' => '7.60',
        'total_gross' => '47.60',
    ]);

    foreach ($defaults as $position => $default) {
        OrderLine::factory()->forOrder($order)->create([
            'position' => $position + 1,
            'label' => 'Weekend ticket',
            'settles_kind' => 'registration',
            'settles_ref' => (string) Str::ulid(),
            'line_gross' => '23.80',
            // The type allows every account and prefers one (ADR-0091): its list
            // does not narrow the offer, only its default speaks.
            'payment_methods' => $default === null ? null : PaymentMethodKeys::ACCOUNTS,
            'default_payment_method' => $default,
        ]);
    }

    // The reservation the first placement fixed: still running, so the order
    // is payable and its confirmation step does not send the payer back.
    Cart::factory()->create([
        'payer_user_id' => $payer->getKey(),
        'status' => CartStatus::CheckedOut,
        'checked_out_order_id' => $order->getKey(),
        'expires_at' => now()->addMinutes(30),
    ]);

    return $order->fresh();
}

function paymentChoiceBrandDefault(?string $key): void
{
    CommerceBrandSettings::factory()->create(['default_payment_method' => $key]);
}

it('ticks the brand default on the cart, and lists the offer in connectable order', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('bank_transfer');
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Show')
            ->has('cart.accounts', 2)
            // The transfer was connected first; the list reads Stripe first.
            ->where('cart.accounts.0.id', $stripe->id)
            ->where('cart.accounts.1.id', $transfer->id)
            ->where('cart.defaultChoice', $transfer->id));
});

it('lets a ticket type default win over the brand default on the cart', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('bank_transfer');
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', 'stripe']]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $stripe->id));
});

it('ticks the offered line default in a mixed cart, a line without one being neutral', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('bank_transfer');
    $payer = User::factory()->create();
    // Two tickets with defaults of their own, one of them not on offer: the
    // offered one is what both lines can be paid with (operator, 2026-10-23).
    paymentChoiceCart($brand, $payer, [['Weekend ticket', 'stripe'], ['Day ticket', 'on_site']]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $stripe->id));

    // A line that leaves it to the brand does not overrule it.
    CartLine::factory()->forCart(Cart::query()->sole())->registration()->create(['label' => 'Party pass', 'position' => 5]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $stripe->id));
});

it('falls back to the brand default when no line names an offered method', function (): void {
    $brand = paymentChoiceBrand();
    [, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('bank_transfer');
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Day ticket', 'on_site']]);
    CartLine::factory()->forCart(Cart::query()->sole())->registration()->create(['label' => 'Party pass', 'position' => 5]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $transfer->id));
});

it('ticks the first offered when the defaults name a method that is not offered', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe] = paymentChoiceAccounts();
    // Neither the brand's nor the type's default is connected here.
    paymentChoiceBrandDefault('mollie');
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', 'unzer']]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $stripe->id));
});

it('ticks the first offered when nobody has a default, whatever order the accounts were connected in', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe] = paymentChoiceAccounts();
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $stripe->id));
});

it('leaves the cart with one offered method showing it as the one to continue with', function (): void {
    $brand = paymentChoiceBrand();
    config()->set('services.stripe.secret', 'sk_test_choice');
    config()->set('services.stripe.webhook_secret', 'whsec_choice');
    $stripe = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_STRIPE)->create();
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    // The cart is never skipped — step one is the basket — and the single
    // method is the ticked one.
    $this->actingAs($payer)
        ->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Show')
            ->has('cart.accounts', 1)
            ->where('cart.defaultChoice', $stripe->id));
});

it('hands an empty offer no default', function (): void {
    $brand = paymentChoiceBrand();
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.accounts', [])
            ->where('cart.defaultChoice', null));
});

it('carries the ticked choice through step two of the cart, and refuses one that is not on offer', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('bank_transfer');
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    $this->actingAs($payer)
        ->post('/cart/choose', ['account' => $transfer->id])
        ->assertRedirect('/cart/confirm');

    $this->actingAs($payer)
        ->get('/cart/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('cart/Confirm')
            ->where('account.id', $transfer->id)
            ->where('account.provider', 'bank_transfer'));

    // The start names another method than the one on record: refused, the
    // way a payer is never held to a list they were not shown.
    $this->actingAs($payer)
        ->post('/cart/checkout', ['account' => $stripe->id, 'accept_terms' => '1'])
        ->assertSessionHasErrors('account');
});

it('refuses a manipulated choice on the cart: unknown, another brand\'s, not yet offered', function (): void {
    $brand = paymentChoiceBrand();
    paymentChoiceAccounts();
    $payer = User::factory()->create();
    paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    $this->withBrand(Brand::factory()->create());
    $foreign = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $this->withBrand($brand);

    foreach ([(string) Str::ulid(), $foreign->id, 'invoice', 'manual'] as $key) {
        $this->actingAs($payer)
            ->post('/cart/choose', ['account' => $key])
            ->assertSessionHasErrors('account');
    }

    $this->actingAs($payer)
        ->get('/cart/confirm')
        ->assertRedirect('/cart');
});

it('ticks the order lines\' default on the pay page of a registration order', function (): void {
    paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('stripe');
    $payer = User::factory()->create();
    $registrationId = (string) Str::ulid();

    $order = Order::factory()->create([
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'status' => OrderStatus::Pending,
        'payer_user_id' => $payer->getKey(),
        'total_gross' => '119.00',
    ]);
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registrationId]);

    // A direct order's lines carry no type default (#616): the brand's.
    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Show')
            ->has('accounts', 2)
            ->where('accounts.0.id', $stripe->id)
            ->where('accounts.1.id', $transfer->id)
            ->where('defaultChoice', $stripe->id));

    // The type's own default beats it, when the lines carry one.
    OrderLine::query()->where('order_id', $order->getKey())->update(['default_payment_method' => 'bank_transfer']);

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultChoice', $transfer->id));
});

it('ticks the order lines\' agreed default on the pay page of a cart order, a line without one being neutral', function (): void {
    paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('bank_transfer');
    $payer = User::factory()->create();

    $shared = paymentChoiceOrder($payer, ['stripe', 'stripe']);

    $this->actingAs($payer)
        ->get('/pay/order/'.$shared->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Order')
            ->has('accounts', 2)
            ->where('defaultChoice', $stripe->id));

    $mixed = paymentChoiceOrder($payer, ['stripe', null]);

    $this->actingAs($payer)
        ->get('/pay/order/'.$mixed->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultChoice', $stripe->id));

    // No line names an offered method: the brand's default.
    $neutral = paymentChoiceOrder($payer, ['on_site', null]);

    $this->actingAs($payer)
        ->get('/pay/order/'.$neutral->getKey())
        ->assertInertia(fn (AssertableInertia $page) => $page->where('defaultChoice', $transfer->id));
});

it('records the pay page choice and refuses a manipulated one on both pairs', function (): void {
    paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    $payer = User::factory()->create();
    $registrationId = (string) Str::ulid();

    $order = Order::factory()->create([
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'status' => OrderStatus::Pending,
        'payer_user_id' => $payer->getKey(),
        'total_gross' => '119.00',
    ]);
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registrationId]);
    $cartOrder = paymentChoiceOrder($payer, [null]);

    // A key that is no account of this brand's offer — a ULID that names
    // nothing, a word, `invoice` before it is offered — is a refused field.
    foreach ([(string) Str::ulid(), 'invoice', 'manual'] as $key) {
        $this->actingAs($payer)
            ->post('/pay/registration/'.$registrationId.'/choose', ['account' => $key])
            ->assertSessionHasErrors('account');
        $this->actingAs($payer)
            ->post('/pay/order/'.$cartOrder->getKey().'/choose', ['account' => $key])
            ->assertSessionHasErrors('account');
    }

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/choose', ['account' => $transfer->id])
        ->assertRedirect('/pay/registration/'.$registrationId.'/confirm');
    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId.'/confirm')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Confirm')
            ->where('account.id', $transfer->id));

    $this->actingAs($payer)
        ->post('/pay/order/'.$cartOrder->getKey().'/choose', ['account' => $stripe->id])
        ->assertRedirect('/pay/order/'.$cartOrder->getKey().'/confirm');
    $this->actingAs($payer)
        ->get('/pay/order/'.$cartOrder->getKey().'/confirm')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Confirm')
            ->where('account.id', $stripe->id));
});

it('skips step one on a pay page that offers one method, as it always did', function (): void {
    paymentChoiceBrand();
    config()->set('services.stripe.secret', 'sk_test_choice');
    config()->set('services.stripe.webhook_secret', 'whsec_choice');
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_STRIPE)->create();
    $payer = User::factory()->create();
    $registrationId = (string) Str::ulid();

    $order = Order::factory()->create([
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'status' => OrderStatus::Pending,
        'payer_user_id' => $payer->getKey(),
        'total_gross' => '119.00',
    ]);
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registrationId]);

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertRedirect('/pay/registration/'.$registrationId.'/confirm');
});

it('starts the cart checkout on the method the payer picked, not the one that was ticked for them', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('stripe');
    $payer = User::factory()->create();
    $cart = paymentChoiceCart($brand, $payer, [['Weekend ticket', null]]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.defaultChoice', $stripe->id));

    // The payer unticked the default and continued with the transfer.
    $this->actingAs($payer)
        ->post('/cart/choose', ['account' => $transfer->id])
        ->assertRedirect('/cart/confirm');
    $this->actingAs($payer)
        ->post('/cart/checkout', ['account' => $transfer->id, 'accept_terms' => '1'])
        ->assertRedirect();

    $order = Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();
    $payment = Payment::withoutBrandScope()->where('order_id', $order->getKey())->sole();

    expect($payment->provider)->toBe('bank_transfer')
        ->and($payment->settlement_account_id)->toBe($transfer->id);
});

it('starts a pay page checkout on the method the payer picked', function (): void {
    paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    paymentChoiceBrandDefault('stripe');
    $payer = User::factory()->create();
    $order = paymentChoiceOrder($payer, [null]);

    $this->actingAs($payer)
        ->post('/pay/order/'.$order->getKey().'/choose', ['account' => $transfer->id])
        ->assertRedirect('/pay/order/'.$order->getKey().'/confirm');

    // A start that names the ticked default instead is a declaration about a
    // list this payer was never shown.
    $this->actingAs($payer)
        ->post('/pay/order/'.$order->getKey().'/start', ['account' => $stripe->id, 'accept_terms' => '1'])
        ->assertSessionHasErrors('account');

    $this->actingAs($payer)
        ->post('/pay/order/'.$order->getKey().'/start', ['account' => $transfer->id, 'accept_terms' => '1'])
        ->assertRedirect();

    expect(Payment::withoutBrandScope()->where('order_id', $order->getKey())->sole()->settlement_account_id)->toBe($transfer->id);
});

it('ticks over the offer the lines\' lists leave, not over the brand\'s whole offer', function (): void {
    $brand = paymentChoiceBrand();
    [$stripe, $transfer] = paymentChoiceAccounts();
    // The brand prefers Stripe, but the one ticket in the cart is payable
    // by transfer only (#618): Stripe is not on offer, so it is not ticked.
    paymentChoiceBrandDefault('stripe');
    $payer = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $payer->getKey());
    CartLine::factory()->forCart($cart)->registration()->create([
        'label' => 'Exhibitor package',
        'payment_methods' => ['bank_transfer'],
        'default_payment_method' => 'bank_transfer',
    ]);

    $this->actingAs($payer)
        ->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.accounts.0.id', $transfer->id)
            ->where('cart.defaultChoice', $transfer->id));

    expect($stripe->id)->not->toBe($transfer->id);
});
