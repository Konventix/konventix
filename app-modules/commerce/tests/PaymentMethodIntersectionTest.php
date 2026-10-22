<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\StartOrderPayment;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;

/**
 * ADR-0091 point 4, D-COM-38 (#618): a cart offers the intersection of the
 * payment methods every live line allows (`CartLine::allowedPaymentMethods()`,
 * null = no narrowing), together with the existing narrowings of
 * `OfferedSettlementAccounts` (products only: no `on_site`; D-COM-35: no late
 * transfer), and refuses with a sentence naming the items when nothing is
 * left. `forOrder()` reads the order lines the same way, so the pay pages and
 * `StartOrderPayment` offer what the checkout did. Invoice in a list keeps no
 * account in; the cart offers it beside the accounts when every line lists
 * it (#619, `InvoiceCheckoutTest`).
 *
 * Helpers prefixed `methodMix*`: Pest helpers are process-global.
 */

/**
 * A brand whose payers can pay by card (Stripe), by transfer and at the
 * door, and a payer's open cart.
 *
 * @return array{0: User, 1: Cart, 2: array<string, SettlementAccount>}
 */
function methodMixCart(bool $withAccounts = true): array
{
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();

    $accounts = $withAccounts ? [
        'stripe' => cartCheckoutAccount(),
        'bank_transfer' => SettlementAccount::factory()->bankTransfer()->create(),
        'on_site' => SettlementAccount::factory()->onSite()->create(),
    ] : [];

    return [$buyer, app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey()), $accounts];
}

/**
 * A registration line of a type that lists `$methods` (null: no list).
 *
 * @param  list<string>|null  $methods
 */
function methodMixTicket(Cart $cart, string $label, ?array $methods, string $net = '50.00', bool $removed = false): CartLine
{
    return CartLine::factory()->forCart($cart)->registration()->create([
        'label' => $label,
        'unit_amount_net' => $net,
        'position' => CartLine::withoutBrandScope()->where('cart_id', $cart->getKey())->count(),
        'payment_methods' => $methods,
        'removed_at' => $removed ? now() : null,
    ]);
}

function methodMixDrink(Cart $cart, string $name = 'Getränke'): CartLine
{
    $product = Product::factory()->published()->create(['name' => $name, 'unit_amount_net' => '2.00']);
    $variant = ProductVariant::factory()->for($product, 'product')->withCapacity(20)->create(['label' => null]);

    return app(AddProductToCart::class)->handle($cart, $variant, 1);
}

/**
 * @return list<string>
 */
function methodMixOffer(Cart $cart): array
{
    return app(OfferedSettlementAccounts::class)->displayForCart($cart)->pluck('provider')->all();
}

/** The sentence of two or more items that share no method. */
function methodMixApart(string $items): string
{
    return "These items share no payment method, so they cannot be paid in one order: {$items}. Please check them out separately.";
}

/** The sentence of items that allow nothing the organizer offers. */
function methodMixUnpayable(string $items): string
{
    return "What these items allow is not offered for this order, so they cannot be paid: {$items}. Please contact the organizer.";
}

it('offers the intersection of every line\'s list', function (): void {
    [, $cart, $accounts] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', ['stripe', 'bank_transfer']);
    methodMixTicket($cart, 'Supporter pass', ['bank_transfer']);

    $offered = app(OfferedSettlementAccounts::class);

    // Only the transfer is on both lists.
    expect(methodMixOffer($cart))->toBe(['bank_transfer'])
        ->and($offered->forCart($cart)->pluck('provider')->all())->toBe(['bank_transfer'])
        ->and($offered->fitsCart($accounts['bank_transfer'], $cart))->toBeTrue()
        ->and($offered->fitsCart($accounts['stripe'], $cart))->toBeFalse()
        ->and($offered->fitsCart($accounts['on_site'], $cart))->toBeFalse()
        ->and($offered->conflictForCart($cart))->toBeNull();
});

it('narrows nothing for a product, a line without a list or an empty list', function (): void {
    [, $cart, $accounts] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', ['stripe']);
    methodMixDrink($cart);

    // The drink allows every account, so the ticket's list decides.
    expect(methodMixOffer($cart))->toBe(['stripe']);

    $unlisted = app(OpenCart::class)->handle($cart->brand_id, User::factory()->create()->getKey());
    methodMixTicket($unlisted, 'Day pass', null);
    methodMixTicket($unlisted, 'Night pass', []);
    methodMixDrink($unlisted);

    expect(methodMixOffer($unlisted))->toEqualCanonicalizing(array_keys($accounts));
});

it('lets a line that was taken out of the cart narrow nothing', function (): void {
    [, $cart] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', null);
    methodMixTicket($cart, 'Exhibitor package', ['stripe'], removed: true);

    expect(methodMixOffer($cart))->toContain('bank_transfer')
        ->and(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBeNull();
});

it('lets the local stand-in for a hosted PSP answer to a card-limited type, and to nothing else', function (): void {
    // `null` is the account a demo or test brand has without a real PSP
    // (LocalHostedCheckoutAdapter): a hosted checkout, so a type limited to
    // card can still be paid on it.
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_NULL]);

    $card = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    methodMixTicket($card, 'Weekend pass', ['stripe']);

    $transfer = app(OpenCart::class)->handle($brand->getKey(), User::factory()->create()->getKey());
    methodMixTicket($transfer, 'Supporter pass', ['bank_transfer']);

    expect(methodMixOffer($card))->toBe([SettlementAccount::PROVIDER_NULL])
        ->and(methodMixOffer($transfer))->toBe([])
        ->and(app(OfferedSettlementAccounts::class)->conflictForCart($transfer))
        ->toBe(methodMixUnpayable('“Supporter pass” (Bank transfer (prepayment))'));
});

it('refuses an empty intersection with a sentence naming both items and what they allow', function (): void {
    [$buyer, $cart, $accounts] = methodMixCart();

    methodMixTicket($cart, 'Aussteller-Paket', ['invoice'], '250.00');
    methodMixDrink($cart);

    $sentence = methodMixApart('“Aussteller-Paket” (Invoice); “Getränke” (Stripe, Bank transfer (prepayment), On site)');

    expect(methodMixOffer($cart))->toBe([])
        ->and(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBe($sentence);

    // The page says it, and the Continue buttons are gone.
    $this->actingAs($buyer)->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 0)
            ->where('cart.paymentMethodsProblem', $sentence)
            ->where('cart.transferNotice', null));

    // A choice posted from a page that is out of date meets the same words.
    $this->actingAs($buyer)->post('/cart/choose', ['account' => $accounts['stripe']->getKey()])
        ->assertSessionHasErrors(['account' => $sentence]);

    // And so does the checkout: nothing is placed.
    $refusal = fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $accounts['stripe'], cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    expect($refusal)->toThrow(CartCheckoutRefusedException::class, $sentence)
        ->and(Order::query()->count())->toBe(0);
});

it('names the items of lists that share nothing, grouped by what they allow', function (): void {
    [, $cart] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', ['stripe']);
    methodMixTicket($cart, 'Day pass', ['stripe']);
    methodMixTicket($cart, 'Supporter pass', ['bank_transfer', 'on_site']);

    expect(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBe(
        methodMixApart('“Weekend pass”, “Day pass” (Stripe); “Supporter pass” (Bank transfer (prepayment), On site)'),
    );
});

it('says that an item cannot be paid at all when the organizer offers nothing it allows', function (): void {
    [$buyer, $cart] = methodMixCart();

    // The brand takes Stripe, transfer and the door; Mollie is not among them.
    methodMixTicket($cart, 'Exhibitor package', ['mollie']);
    methodMixDrink($cart);

    $sentence = methodMixUnpayable('“Exhibitor package” (Mollie)');

    expect(methodMixOffer($cart))->toBe([])
        ->and(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBe($sentence);

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.paymentMethodsProblem', $sentence));
});

it('leaves a brand with no account its own sentence, and a free cart alone', function (): void {
    [$buyer, $cart] = methodMixCart(withAccounts: false);

    methodMixTicket($cart, 'Weekend pass', ['stripe']);

    expect(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBeNull();

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 0)
            ->where('cart.paymentMethodsProblem', null));
});

it('asks no list of a cart a coupon or a price took to zero', function (): void {
    [$buyer, $cart] = methodMixCart();

    // Spec §8: a €0 cart picks no method at all.
    methodMixTicket($cart, 'Free pass', ['invoice'], '0.00');

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.zeroTotal', true)
            ->where('cart.paymentMethodsProblem', null));
});

it('offers invoice where it is all the lines share, and does not blame the lists', function (): void {
    [$buyer, $cart] = methodMixCart();

    // No account is on both lists; invoice is (#619): it is offered beside
    // the empty account offer, and nobody is told to pay separately.
    methodMixTicket($cart, 'Exhibitor package', ['invoice']);
    methodMixTicket($cart, 'Sponsor package', ['invoice', 'stripe']);

    expect(methodMixOffer($cart))->toBe([])
        ->and(app(OfferedSettlementAccounts::class)->offersInvoiceForCart($cart))->toBeTrue()
        ->and(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBeNull();

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.accounts.0.id', 'invoice')
            ->where('cart.paymentMethodsProblem', null));
});

it('re-vets the chosen account at checkout against every line\'s list', function (): void {
    [$buyer, $cart, $accounts] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', ['bank_transfer']);
    methodMixDrink($cart);

    $place = fn (string $provider) => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $accounts[$provider], cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    // An offer exists, so this is the refusal of one account: no order.
    expect(fn () => $place('stripe'))->toThrow(CartCheckoutRefusedException::class, 'is not offered')
        ->and(fn () => $place('on_site'))->toThrow(CartCheckoutRefusedException::class, 'is not offered')
        ->and(Order::query()->count())->toBe(0);

    $place('bank_transfer');

    expect(Order::query()->where('settles_type', 'cart')->count())->toBe(1);
});

it('offers on the pay page what the checkout offered, and refuses a start outside the lines\' lists', function (): void {
    [$buyer, $cart, $accounts] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', ['stripe', 'bank_transfer']);
    methodMixDrink($cart);

    expect(methodMixOffer($cart))->toBe(['stripe', 'bank_transfer']);

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $accounts['stripe'], cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    $order = Order::query()->where('settles_type', 'cart')->sole();
    $lines = OrderLine::query()->where('order_id', $order->getKey())->get();

    // The list travelled to the order line; the drink carries none.
    expect($lines->firstWhere('settles_kind', 'registration')->payment_methods)->toBe(['stripe', 'bank_transfer'])
        ->and($lines->firstWhere('settles_kind', 'product')->payment_methods)->toBeNull();

    $offered = app(OfferedSettlementAccounts::class)->forOrder($order);

    // The door account is connected and the brand offers it; the ticket does not.
    expect($offered->pluck('provider')->all())->toBe(['stripe', 'bank_transfer'])
        ->and(fn () => app(StartOrderPayment::class)->handle($order, $accounts['on_site']))->toThrow(ValidationException::class);

    app(StartOrderPayment::class)->handle($order, $accounts['bank_transfer']);

    expect($order->fresh()->settlement_due_on)->not->toBeNull();
});

it('offers an order whose lines carry no list every account, as before', function (): void {
    [$buyer, $cart, $accounts] = methodMixCart();

    methodMixTicket($cart, 'Weekend pass', null);
    methodMixDrink($cart);

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $accounts['stripe'], cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    $order = Order::query()->where('settles_type', 'cart')->sole();

    expect(app(OfferedSettlementAccounts::class)->forOrder($order)->pluck('provider')->all())->toBe(['stripe', 'bank_transfer', 'on_site']);
});

/**
 * D-COM-35 beside the lists. The event starts on Friday 20 November 2026 at
 * 16:00 in Berlin, so a transfer for goods collected there is due by the
 * 19th at the latest.
 *
 * @return array{0: User, 1: Cart, 2: array<string, SettlementAccount>}
 */
function methodMixPickupCart(string $now): array
{
    test()->travelTo(Carbon::parse($now, 'Europe/Berlin'));

    [$buyer, $cart, $accounts] = methodMixCart();
    app(UpdateBrandMailSettings::class)->handle($cart->brand_id, new MailSettingsData(
        fromName: 'SXLAN',
        fromAddress: 'no-reply@sxlan.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));

    $eventId = (string) Str::ulid();
    fulfillmentPickupPoint($eventId);
    fulfillmentTicket($eventId, (string) $buyer->getKey());
    EventSchedule::factory()->forEvent($eventId)->startingAt('2026-11-20 16:00:00', 'Europe/Berlin')->create();
    app(AddProductToCart::class)->handle($cart, fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId), 2);

    return [$buyer, $cart->fresh(), $accounts];
}

it('applies the late-transfer rule beside the lists, and blames it only when it is what removed the transfer', function (): void {
    [$buyer, $cart] = methodMixPickupCart('2026-11-20 00:30:00');

    $notice = 'Bank transfer is not offered for this order: its goods are collected at the event, and a transfer could no longer be due by the day before it.';

    // The ticket allows the transfer; the rule takes it out.
    methodMixTicket($cart, 'Weekend pass', ['stripe', 'bank_transfer']);

    expect(methodMixOffer($cart))->toBe(['stripe']);

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.transferNotice', $notice)
            ->where('cart.paymentMethodsProblem', null));
});

it('does not blame the late-transfer rule for a transfer the ticket never listed', function (): void {
    [$buyer, $cart] = methodMixPickupCart('2026-11-20 00:30:00');

    methodMixTicket($cart, 'Card pass', ['stripe']);

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.transferNotice', null));
});

it('keeps the transfer for goods collected early enough, if the lists allow it', function (): void {
    [, $cart] = methodMixPickupCart('2026-11-01 10:00:00');

    methodMixTicket($cart, 'Weekend pass', ['stripe', 'bank_transfer']);

    expect(methodMixOffer($cart))->toBe(['stripe', 'bank_transfer']);
});

it('refuses with the sentence when the late-transfer rule takes the only method a ticket allows', function (): void {
    [$buyer, $cart, $accounts] = methodMixPickupCart('2026-11-20 00:30:00');

    methodMixTicket($cart, 'Weekend pass', ['bank_transfer']);

    $sentence = methodMixUnpayable('“Weekend pass” (Bank transfer (prepayment))');

    expect(methodMixOffer($cart))->toBe([])
        ->and(app(OfferedSettlementAccounts::class)->conflictForCart($cart))->toBe($sentence);

    // The notice explains why the transfer is missing; the sentence, why nothing is left.
    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.paymentMethodsProblem', $sentence)
            ->where('cart.transferNotice', fn ($value) => is_string($value)));

    expect(app(OfferedSettlementAccounts::class)->fitsCart($accounts['bank_transfer'], $cart))->toBeFalse();
});
