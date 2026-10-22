<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\FulfillmentRefusal;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\IssuedAdmission;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\RegistrationEvent;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;

/**
 * F5b (D-COM-21, D-PLT-23, ADR-0085, ADR-0087 point 2): goods collected at
 * the event are sold only to a buyer who already holds a valid ticket to it
 * in their own name — asked of Platform's `TicketHolding` when the goods go
 * into the cart and again at checkout — and the order is bound to the
 * product's event and to that ticket. A product order of another type takes
 * its event from its products. Fixtures are the `fulfillment*` helpers in
 * this module's Helpers.php.
 */
it('lets a ticket holder put the goods into the cart', function (): void {
    $brand = fulfillmentBrand();
    [, $buyer, , $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    expect(app(AddProductToCart::class)->handle($cart, $variant, 3)->quantity)->toBe(3);
});

it('refuses the goods to a buyer without a ticket to the event, and takes no stock', function (): void {
    $brand = fulfillmentBrand();
    [, , , $variant] = fulfillmentPickupAtEvent();
    $stranger = User::factory()->create();
    // A ticket to another event does not count.
    fulfillmentTicket((string) Str::ulid(), (string) $stranger->getKey());
    $cart = app(OpenCart::class)->handle($brand->getKey(), $stranger->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::NoTicket)
            ->and($e->getMessage())->toContain('Club Mate'));

    expect(CartLine::query()->count())->toBe(0)
        ->and($variant->fresh()->stock_consumed)->toBe(0);
});

it('counts only a ticket held in the buyer\'s own name, not one they only bought or that was revoked', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, , , $variant] = fulfillmentPickupAtEvent();
    $buyer = User::factory()->create();
    Admission::factory()->create(['event_id' => $eventId, 'buyer_user_id' => $buyer->getKey(), 'holder_user_id' => null]);
    Admission::factory()->assigned((string) $buyer->getKey())->revoked()->create(['event_id' => $eventId]);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(FulfillmentRefusedException::class);
});

it('answers the store endpoint with the ticket rule on the quantity field', function (): void {
    fulfillmentBrand();
    [, , , $variant] = fulfillmentPickupAtEvent();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->post('/cart/lines', ['variantId' => $variant->getKey(), 'quantity' => 1])
        ->assertRedirect()
        ->assertSessionHasErrors('quantity');

    expect(session('errors')->get('quantity')[0])->toContain('ticket');
});

it('binds the order to the product\'s event and to the ticket the buyer holds', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, $buyer, $ticket, $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 2);
    $account = cartCheckoutAccount();

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    $order = Order::query()->sole();

    expect($order->fulfillment_type)->toBe(FulfillmentType::PickupAtEvent)
        ->and($order->event_id)->toBe($eventId)
        ->and($order->admission_id)->toBe($ticket->getKey());
});

it('asks again at checkout and refuses when the ticket was revoked while the goods sat in the cart', function (): void {
    $brand = fulfillmentBrand();
    [, $buyer, $ticket, $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 2);
    $account = cartCheckoutAccount();

    $ticket->forceFill(['state' => AdmissionState::Revoked])->save();

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer)))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::NoTicket));

    expect(Order::query()->count())->toBe(0)
        ->and(Cart::query()->sole()->isOpen())->toBeTrue();
});

it('binds the order to the ticket the buyer holds at checkout, not the one they held when adding', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, $buyer, $ticket, $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    $ticket->forceFill(['state' => AdmissionState::Revoked])->save();
    $second = fulfillmentTicket($eventId, (string) $buyer->getKey());

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    expect(Order::query()->sole()->admission_id)->toBe($second->getKey());
});

it('sends the buyer back to the cart with the reason when the ticket went before the checkout', function (): void {
    $brand = fulfillmentBrand();
    [, $buyer, $ticket, $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    $account = cartCheckoutAccount();
    $this->actingAs($buyer)->post('/cart/choose', ['account' => $account->id])->assertRedirect('/cart/confirm');

    $ticket->forceFill(['state' => AdmissionState::Revoked])->save();

    $this->actingAs($buyer)
        ->post('/cart/checkout', ['account' => $account->id])
        ->assertRedirect('/cart');

    expect(Order::query()->count())->toBe(0);
});

it('requires an event on the product, refusing the data error rather than selling it', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $variant = fulfillmentVariant(FulfillmentType::PickupAtEvent, null);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::NoEvent));
});

it('links a product order to its products\' event, and a ticket order beside a product of the same event', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $eventId = (string) Str::ulid();
    $shirt = fulfillmentVariant(FulfillmentType::None, $eventId);
    $sticker = fulfillmentVariant(FulfillmentType::None);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $shirt, 1);
    // A product without an event abstains.
    app(AddProductToCart::class)->handle($cart, $sticker, 1);
    $registration = CartLine::factory()->forCart($cart)->registration()->create(['label' => 'Ticket']);
    $row = new RegistrationEvent(['registration_id' => $registration->ref_id, 'event_id' => $eventId]);
    $row->brand_id = $brand->getKey();
    $row->save();

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    $order = Order::query()->sole();

    expect($order->event_id)->toBe($eventId)
        ->and($order->fulfillment_type)->toBe(FulfillmentType::None)
        ->and($order->admission_id)->toBeNull();
});

it('leaves a product order unlinked when its products name two events', function (): void {
    $brand = fulfillmentBrand();
    $buyer = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, fulfillmentVariant(FulfillmentType::None, (string) Str::ulid()), 1);
    app(AddProductToCart::class)->handle($cart, fulfillmentVariant(FulfillmentType::None, (string) Str::ulid()), 1);

    app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    expect(Order::query()->sole()->event_id)->toBeNull();
});

/**
 * A ticket `$buyer` paid for and that is not in their name: a paid registration
 * order of theirs for `$eventId` and the admission issued for it (Commerce's
 * projection of it), the admission itself assigned to somebody else.
 */
function pickupTicketBoughtForSomeoneElse(Brand $brand, User $buyer, string $eventId): Order
{
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->paid()->forPayer((string) $buyer->getKey())->settles('registration', $registrationId)->create(['event_id' => $eventId]);
    $admission = Admission::factory()->assigned((string) User::factory()->create()->getKey())->create(['event_id' => $eventId, 'buyer_user_id' => $buyer->getKey()]);

    $issued = new IssuedAdmission([
        'admission_id' => $admission->getKey(),
        'registration_id' => $registrationId,
        'ticket_reference' => 'ABCD-EFGH',
        'issued_at' => now(),
    ]);
    $issued->brand_id = $brand->getKey();
    $issued->save();

    return $order;
}

it('tells a buyer without a ticket to assign the one they bought to themselves, and where', function (): void {
    $brand = fulfillmentBrand();
    [, , , $variant] = fulfillmentPickupAtEvent();
    $stranger = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $stranger->getKey());

    try {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
        $this->fail('The goods were put into the cart without a ticket.');
    } catch (FulfillmentRefusedException $e) {
        // Nothing was bought: the general advice, no claim about a purchase.
        expect($e->reason)->toBe(FulfillmentRefusal::NoTicket)
            ->and($e->getMessage())->toContain('My tickets')
            ->and($e->getMessage())->toContain('assigned it to yourself')
            ->and($e->getMessage())->not->toContain('You bought a ticket')
            ->and($e->ticketsUrl())->toBe('/my/tickets');
    }
});

it('says outright that the ticket the buyer paid for is not assigned to them', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, , , $variant] = fulfillmentPickupAtEvent();
    $buyer = User::factory()->create();
    pickupTicketBoughtForSomeoneElse($brand, $buyer, $eventId);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    try {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
        $this->fail('The goods were put into the cart without a ticket in the buyer\'s name.');
    } catch (FulfillmentRefusedException $e) {
        expect($e->getMessage())->toContain('You bought a ticket for this event')
            ->and($e->getMessage())->toContain('assign it to yourself under “My tickets”')
            ->and($e->ticketsUrl())->toBe('/my/tickets');
    }
});

it('does not claim a purchase for a ticket that was revoked, another event, another buyer or an unpaid order', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, , , $variant] = fulfillmentPickupAtEvent();
    $buyer = User::factory()->create();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    // Another event's ticket, another buyer's ticket, an order not paid yet.
    pickupTicketBoughtForSomeoneElse($brand, $buyer, (string) Str::ulid());
    pickupTicketBoughtForSomeoneElse($brand, User::factory()->create(), $eventId);
    pickupTicketBoughtForSomeoneElse($brand, $buyer, $eventId)->forceFill(['status' => OrderStatus::Pending])->save();

    try {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
        $this->fail('The goods were put into the cart.');
    } catch (FulfillmentRefusedException $e) {
        expect($e->getMessage())->not->toContain('You bought a ticket');
    }

    // The projection empties when the admission is revoked: nothing to assign.
    IssuedAdmission::withoutBrandScope()->delete();
    $paid = pickupTicketBoughtForSomeoneElse($brand, $buyer, $eventId);
    IssuedAdmission::withoutBrandScope()->delete();

    try {
        app(AddProductToCart::class)->handle($cart, $variant, 1);
        $this->fail('The goods were put into the cart.');
    } catch (FulfillmentRefusedException $e) {
        expect($e->getMessage())->not->toContain('You bought a ticket')
            ->and($paid->status->value)->toBe('paid');
    }
});

it('counts a ticket bought with a registration line of a cart order too', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, , , $variant] = fulfillmentPickupAtEvent();
    $buyer = User::factory()->create();
    $registrationId = (string) Str::ulid();
    $order = Order::factory()->paid()->forPayer((string) $buyer->getKey())->settles('cart', (string) Str::ulid())->create(['event_id' => $eventId]);
    OrderLine::factory()->forOrder($order)->create(['settles_kind' => 'registration', 'settles_ref' => $registrationId]);
    $issued = new IssuedAdmission(['admission_id' => (string) Str::ulid(), 'registration_id' => $registrationId, 'ticket_reference' => 'ABCD-EFGH', 'issued_at' => now()]);
    $issued->brand_id = $brand->getKey();
    $issued->save();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->getMessage())->toContain('You bought a ticket for this event'));
});

it('hands the product page and the cart page the way to My tickets', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, , $ticket, $variant] = fulfillmentPickupAtEvent();
    $stranger = User::factory()->create();

    $this->actingAs($stranger)
        ->post('/cart/lines', ['variantId' => $variant->getKey(), 'quantity' => 1])
        ->assertSessionHasErrors(['quantity', 'ticketsUrl']);

    expect(session('errors')->get('ticketsUrl')[0])->toBe('/my/tickets');

    // The cart page: a buyer whose ticket was revoked after the goods went in.
    $buyer = User::factory()->create();
    $own = fulfillmentTicket($eventId, (string) $buyer->getKey());
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);
    $own->forceFill(['state' => AdmissionState::Revoked])->save();
    $this->app->forgetScopedInstances();

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cart.fulfillmentProblem', fn (string $problem): bool => str_contains($problem, 'My tickets'))
            ->where('cart.fulfillmentProblemUrl', '/my/tickets'));
});

it('offers no ticket link for the other refusals', function (): void {
    expect(FulfillmentRefusedException::noPickupPoint('Club Mate')->ticketsUrl())->toBeNull()
        ->and(FulfillmentRefusedException::otherEvent('Club Mate')->ticketsUrl())->toBeNull()
        ->and(FulfillmentRefusedException::mixedCart([FulfillmentType::None, FulfillmentType::Pickup])->ticketsUrl())->toBeNull();
});
