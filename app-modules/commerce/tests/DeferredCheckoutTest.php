<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Enums\PaymentStatus;
use Konventix\Commerce\Events\CartCheckedOut;
use Konventix\Commerce\Events\OrderPlaced;
use Konventix\Commerce\Events\OrderSettlementDeferred;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Payment;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * ADR-0071 point 1, spec §2.1/§2.3: a live, connected deferred row is a
 * button like any PSP's, on the registration pay page, the order pay page
 * and the cart — except `on_site` for a cart of shop products only. The
 * bank details never leave the console.
 */
beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-09-28 10:00:00'));
});

function deferredCheckoutBrand(): Brand
{
    $brand = test()->withBrand();
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

/**
 * @return array{0: User, 1: Order, 2: string}
 */
function deferredCheckoutRegistrationOrder(OrderStatus $status = OrderStatus::Pending): array
{
    $payer = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->create([
        'status' => $status,
        'settles_type' => 'registration',
        'settles_id' => $registrationId,
        'payer_user_id' => $payer->getKey(),
        'total_gross' => '119.00',
        'currency' => 'EUR',
    ]);

    return [$payer, $order, $registrationId];
}

it('offers each live deferred row as a button beside a PSP, and never hands the page its details', function (): void {
    $this->withBrand();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    SettlementAccount::factory()->bankTransfer()->create();
    SettlementAccount::factory()->onSite()->create(['checkout_label' => 'An der Abendkasse']);
    SettlementAccount::factory()->bankTransfer()->disconnected()->create();
    [$payer, , $registrationId] = deferredCheckoutRegistrationOrder();

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Show')
            ->has('accounts', 3)
            ->where('accounts.0.provider', 'mollie')
            ->where('accounts.1.provider', 'bank_transfer')
            ->where('accounts.1.label', __('Bank transfer (prepayment)'))
            ->where('accounts.2.provider', 'on_site')
            ->where('accounts.2.label', 'An der Abendkasse')
            ->missing('accounts.1.details')
            ->missing('accounts.1.iban'));

    expect($this->get('/pay/registration/'.$registrationId)->getContent())->not->toContain('DE89370400440532013000');
});

it('starts a bank transfer from the pay page and lands the payer on their order', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    $account = SettlementAccount::factory()->bankTransfer()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder();

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/start', ['account' => $account->id])
        ->assertRedirect(route('commerce.mine.show', ['order' => $order->id]));

    $payment = Payment::query()->where('order_id', $order->id)->sole();
    expect($payment->provider)->toBe('bank_transfer')
        ->and($payment->status)->toBe(PaymentStatus::Pending)
        ->and($order->fresh()->settlement_due_on?->toDateString())->toBe('2026-10-05');
    Event::assertDispatched(OrderSettlementDeferred::class);
});

it('answers a repeated start with the same order page and no second payment', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->onSite()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder();

    $this->actingAs($payer)->post('/pay/registration/'.$registrationId.'/start', ['account' => $account->id])
        ->assertRedirect(route('commerce.mine.show', ['order' => $order->id]));
    $this->actingAs($payer)->post('/pay/registration/'.$registrationId.'/start', ['account' => $account->id])
        ->assertRedirect(route('commerce.mine.show', ['order' => $order->id]));

    expect(Payment::query()->where('order_id', $order->id)->count())->toBe(1);
});

it('keeps an overdue bank transfer order payable — the deadline is shown, never enforced', function (): void {
    $this->withBrand();
    // A hosted account too, so the sixty-minute rule would otherwise apply.
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $transfer);
    $order->forceFill(['settlement_due_on' => '2026-09-30'])->save();

    $this->travel(30)->days();

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Show')
            ->where('payable', true)
            ->where('refusalReason', null)
            // #358: the page words the due day as a deadline to pay by,
            // never as a reservation that has been released.
            ->where('awaitingSettlementVia', 'bank_transfer')
            ->where('settlementDueOn', '2026-09-30'));
});

/**
 * #358: a payer who ordered by transfer and now switches to a card must not
 * see the transfer's due day stated as a hold on the confirmation step — the
 * order, not the chosen account, is what awaits the transfer.
 */
it('tells the confirmation step the order awaits a transfer even when another account was chosen', function (): void {
    $this->withBrand();
    $mollie = SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder();
    deferredPendingPayment($order, SettlementAccount::PROVIDER_BANK_TRANSFER, $transfer);
    $order->forceFill(['settlement_due_on' => '2026-10-05'])->save();

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/choose', ['account' => $mollie->id])
        ->assertRedirect();

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId.'/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Confirm')
            ->where('account.provider', 'mollie')
            ->where('awaitingSettlementVia', 'bank_transfer')
            ->where('settlementDueOn', '2026-10-05'));
});

it('offers the deferred providers to a payment_reversed order', function (): void {
    $this->withBrand();
    $account = SettlementAccount::factory()->onSite()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder(OrderStatus::PaymentReversed);

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/start', ['account' => $account->id])
        ->assertRedirect(route('commerce.mine.show', ['order' => $order->id]));

    expect($order->fresh()->pendingDeferredPayment()?->provider)->toBe('on_site');
});

it('offers on_site to a cart holding a registration, never to a cart of shop products only', function (): void {
    $brand = deferredCheckoutBrand();
    SettlementAccount::factory()->bankTransfer()->create();
    SettlementAccount::factory()->onSite()->create();
    $offered = app(OfferedSettlementAccounts::class);

    $shopOnly = app(OpenCart::class)->handle($brand->getKey(), (string) Str::ulid());
    CartLine::factory()->forCart($shopOnly)->create(['kind' => CartLineKind::Product]);

    $mixed = app(OpenCart::class)->handle($brand->getKey(), (string) Str::ulid());
    CartLine::factory()->forCart($mixed)->create(['kind' => CartLineKind::Product]);
    CartLine::factory()->forCart($mixed)->registration()->create(['position' => 1]);

    expect($offered->forCart($shopOnly)->pluck('provider')->all())->toBe(['bank_transfer'])
        ->and($offered->forCart($mixed)->pluck('provider')->all())->toBe(['bank_transfer', 'on_site']);
});

it('ignores removed lines when it decides a cart is shop products only', function (): void {
    $brand = deferredCheckoutBrand();
    SettlementAccount::factory()->onSite()->create();

    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) Str::ulid());
    CartLine::factory()->forCart($cart)->create(['kind' => CartLineKind::Product]);
    CartLine::factory()->forCart($cart)->registration()->create(['position' => 1, 'removed_at' => now()]);

    expect(app(OfferedSettlementAccounts::class)->forCart($cart))->toHaveCount(0);
});

it('checks a cart out on site: order placed, pending on_site payment, payer sent to the order', function (): void {
    Event::fake([CartCheckedOut::class, OrderPlaced::class, OrderSettlementDeferred::class]);
    $brand = deferredCheckoutBrand();
    $user = User::factory()->create();
    $account = SettlementAccount::factory()->onSite()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $user->getKey());
    CartLine::factory()->forCart($cart)->registration()->create(['unit_amount_net' => '50.00']);

    $redirect = app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));

    $order = Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();
    expect($redirect->url)->toBe(route('commerce.mine.show', ['order' => $order->id]))
        ->and($order->pendingDeferredPayment()?->provider)->toBe('on_site')
        ->and($cart->fresh()->status)->toBe(CartStatus::CheckedOut);

    // The cart path says it once each way: checked out, placed, deferred.
    Event::assertDispatchedTimes(CartCheckedOut::class, 1);
    Event::assertDispatchedTimes(OrderPlaced::class, 1);
    Event::assertDispatchedTimes(OrderSettlementDeferred::class, 1);
    Event::assertDispatched(OrderSettlementDeferred::class, fn (OrderSettlementDeferred $event): bool => $event->orderId === $order->id
        && $event->provider === SettlementAccount::PROVIDER_ON_SITE
        && $event->settlesType === 'cart'
        && $event->settlesId === $cart->id);
});

it('refuses on_site for a cart of shop products only before any order exists', function (): void {
    $brand = deferredCheckoutBrand();
    $user = User::factory()->create();
    $account = SettlementAccount::factory()->onSite()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $user->getKey());
    CartLine::factory()->forCart($cart)->create(['kind' => CartLineKind::Product]);

    Event::fake([CartCheckedOut::class, OrderPlaced::class, OrderSettlementDeferred::class]);

    // The refusal says which account and brand were not offered.
    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user)))
        ->toThrow(CartCheckoutRefusedException::class, "Settlement account [{$account->id}] is not offered for brand [{$brand->getKey()}].");
    expect(Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->exists())->toBeFalse();
    Event::assertNotDispatched(CartCheckedOut::class);
    Event::assertNotDispatched(OrderPlaced::class);
    Event::assertNotDispatched(OrderSettlementDeferred::class);
});

it('still offers nothing for the manual provider', function (): void {
    $brand = deferredCheckoutBrand();
    SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_MANUAL]);

    expect(app(OfferedSettlementAccounts::class)->forBrand($brand->getKey()))->toHaveCount(0);
});

/**
 * Review fix round 1: an on-site cart order has no hold — `endsFor()` is
 * null once the payer chose the entrance — and the cart arm of
 * `refusalReason()` refused a missing hold as "the reservation has run
 * out". A second, hosted account keeps the page from skipping step one.
 */
it('keeps an on-site cart order payable on its pay page though it carries no hold', function (): void {
    $brand = deferredCheckoutBrand();
    $user = User::factory()->create();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $account = SettlementAccount::factory()->onSite()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), (string) $user->getKey());
    CartLine::factory()->forCart($cart)->registration()->create(['unit_amount_net' => '50.00']);
    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($user));
    $order = Order::query()->where('settles_type', 'cart')->where('settles_id', $cart->id)->sole();

    $this->travel(2)->hours();

    $this->actingAs($user)
        ->get('/pay/order/'.$order->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Order')
            ->where('payable', true)
            ->where('refusalReason', null)
            ->where('awaitingSettlementVia', 'on_site')
            ->where('settlementDueOn', null)
            ->has('accounts', 2));
});

it('narrows an order of shop products only to no on_site, and a registration line brings it back', function (): void {
    $brand = deferredCheckoutBrand();
    SettlementAccount::factory()->bankTransfer()->create();
    SettlementAccount::factory()->onSite()->create();
    $offered = app(OfferedSettlementAccounts::class);

    $cartOrder = fn (): Order => Order::factory()->create([
        'settles_type' => 'cart',
        'settles_id' => (string) Str::ulid(),
    ]);

    $shopOnly = $cartOrder();
    OrderLine::factory()->forOrder($shopOnly)->create(['settles_kind' => 'product', 'settles_ref' => (string) Str::ulid()]);

    $mixed = $cartOrder();
    OrderLine::factory()->forOrder($mixed)->create(['settles_kind' => 'product', 'settles_ref' => (string) Str::ulid()]);
    OrderLine::factory()->forOrder($mixed)->create(['position' => 2, 'settles_kind' => 'registration', 'settles_ref' => (string) Str::ulid()]);

    expect($shopOnly->brand_id)->toBe($brand->getKey())
        ->and($offered->forOrder($shopOnly)->pluck('provider')->all())->toBe(['bank_transfer'])
        ->and($offered->forOrder($mixed)->pluck('provider')->all())->toBe(['bank_transfer', 'on_site']);
});

it('walks choose, confirm and start with a deferred account on a brand offering several', function (): void {
    $this->withBrand();
    Event::fake([OrderSettlementDeferred::class]);
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    $transfer = SettlementAccount::factory()->bankTransfer()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder();

    // Several accounts: the page renders step one rather than skipping it.
    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Show')
            ->has('accounts', 2)
            // Nothing chosen yet: the order awaits no settlement.
            ->where('awaitingSettlementVia', null)
            ->where('settlementDueOn', null));

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/choose', ['account' => $transfer->id])
        ->assertRedirect();

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId.'/confirm')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Confirm')
            ->where('singleAccount', false)
            ->where('account.provider', 'bank_transfer')
            ->where('awaitingSettlementVia', null));

    $this->actingAs($payer)
        ->post('/pay/registration/'.$registrationId.'/start', ['account' => $transfer->id])
        ->assertRedirect(route('commerce.mine.show', ['order' => $order->id]));

    expect($order->fresh()->pendingDeferredPayment()?->provider)->toBe('bank_transfer')
        ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(1);
    Event::assertDispatched(OrderSettlementDeferred::class);
});

/**
 * #373: a hosted payment running is not a deferred one — both pay pages
 * hand the Vue notice null props, so it renders nothing and the page keeps
 * its "waiting for the provider" wording.
 */
it('hands both pay pages null deferred props while a hosted payment is running', function (): void {
    $this->withBrand();
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_MOLLIE)->create();
    SettlementAccount::factory()->bankTransfer()->create();
    [$payer, $order, $registrationId] = deferredCheckoutRegistrationOrder();
    Payment::factory()->create([
        'order_id' => $order->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'status' => PaymentStatus::Pending,
        'external_id' => 'tr_running',
    ]);
    $order->forceFill(['settlement_due_on' => '2026-10-05'])->save();

    $this->actingAs($payer)
        ->get('/pay/registration/'.$registrationId)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Show')
            ->where('awaitingSettlementVia', null)
            ->where('settlementDueOn', null));

    $cartOrder = deferredCartOrder(['registration']);
    $cartOrder->forceFill(['payer_user_id' => $payer->getKey()])->save();
    Payment::factory()->create([
        'order_id' => $cartOrder->id,
        'provider' => SettlementAccount::PROVIDER_MOLLIE,
        'status' => PaymentStatus::Pending,
        'external_id' => 'tr_running_cart',
    ]);

    $this->actingAs($payer)
        ->get('/pay/order/'.$cartOrder->id)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('pay/Order')
            ->where('awaitingSettlementVia', null)
            ->where('settlementDueOn', null));
});
