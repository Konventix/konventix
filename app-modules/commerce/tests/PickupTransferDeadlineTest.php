<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\StartOrderPayment;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Exceptions\CartCheckoutRefusedException;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\UnpaidOrderSelection;
use Konventix\Commerce\Settlement\OfferedSettlementAccounts;
use Konventix\Commerce\Settlement\PickupTransferLimits;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Platform\Models\Brand;

/**
 * D-COM-35 (#597): a bank transfer for goods collected at the event is due at
 * the latest on the day before the event starts (the event's zone), and an
 * order placed too late for that is offered only the methods that settle at
 * once. The event of every test starts on Friday 20 November 2026 at 16:00 in
 * Berlin, so the last due day is Thursday the 19th; the brand counts its days
 * in Berlin too. Helpers are prefixed `pickupTransfer*`.
 */

/**
 * A brand with a fourteen-day bank transfer and a card account, and a cart
 * holding two drinks to collect at the event, filled at `$now` (Berlin).
 *
 * @return array{0: Brand, 1: User, 2: Cart, 3: SettlementAccount, 4: SettlementAccount, 5: string}
 */
function pickupTransferCart(string $now, bool $scheduled = true, FulfillmentType $type = FulfillmentType::PickupAtEvent): array
{
    test()->travelTo(Carbon::parse($now, 'Europe/Berlin'));

    $brand = fulfillmentBrand();
    app(UpdateBrandMailSettings::class)->handle($brand->id, new MailSettingsData(
        fromName: 'SXLAN',
        fromAddress: 'no-reply@sxlan.test',
        replyTo: null,
        timezone: 'Europe/Berlin',
    ));

    [$eventId, $buyer, , $variant] = fulfillmentPickupAtEvent();

    if ($type !== FulfillmentType::PickupAtEvent) {
        $variant = fulfillmentVariant($type);
    }

    if ($scheduled) {
        EventSchedule::factory()->forEvent($eventId)->startingAt('2026-11-20 16:00:00', 'Europe/Berlin')->create();
    }

    $transfer = SettlementAccount::factory()->bankTransfer(14)->create();
    $card = cartCheckoutAccount();

    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 2);

    return [$brand, $buyer, $cart->fresh(), $transfer, $card, $eventId];
}

function pickupTransferCheckout(Cart $cart, SettlementAccount $account, User $buyer): Order
{
    app(PlaceOrderFromCart::class)->handle($cart, $account, cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer));

    return Order::query()->where('settles_id', $cart->getKey())->sole();
}

/**
 * @return list<string>
 */
function pickupTransferProviders(Cart $cart): array
{
    return app(OfferedSettlementAccounts::class)->displayForCart($cart)->pluck('provider')->all();
}

it('keeps the account\'s own payment window for an order placed early enough', function (): void {
    [, $buyer, $cart, $transfer] = pickupTransferCart('2026-11-01 10:00:00');

    expect(pickupTransferProviders($cart))->toContain(SettlementAccount::PROVIDER_BANK_TRANSFER);

    $order = pickupTransferCheckout($cart, $transfer, $buyer);

    expect($order->fulfillment_type)->toBe(FulfillmentType::PickupAtEvent)
        ->and($order->settlement_due_on?->toDateString())->toBe('2026-11-15');
});

it('caps the due day of a later order at the day before the event', function (): void {
    [, $buyer, $cart, $transfer] = pickupTransferCart('2026-11-12 10:00:00');

    // Fourteen days would be the 26th, six days after the event.
    $order = pickupTransferCheckout($cart, $transfer, $buyer);

    expect($order->settlement_due_on?->toDateString())->toBe('2026-11-19');
});

it('caps a transfer chosen on the pay page of an order placed by card', function (): void {
    [, $buyer, $cart, $transfer, $card] = pickupTransferCart('2026-11-12 10:00:00');
    $order = pickupTransferCheckout($cart, $card, $buyer);

    expect(app(OfferedSettlementAccounts::class)->forOrder($order)->pluck('provider')->all())->toContain(SettlementAccount::PROVIDER_BANK_TRANSFER);

    app(StartOrderPayment::class)->handle($order, $transfer);

    expect($order->fresh()->settlement_due_on?->toDateString())->toBe('2026-11-19');
});

it('still offers a transfer late on the day before the event, due that very day, and lets it lapse on the event\'s morning', function (): void {
    // 23:30 in Berlin; already the 19th's evening, still the day before.
    [$brand, $buyer, $cart, $transfer] = pickupTransferCart('2026-11-19 23:30:00');

    expect(pickupTransferProviders($cart))->toContain(SettlementAccount::PROVIDER_BANK_TRANSFER);

    $order = pickupTransferCheckout($cart, $transfer, $buyer);

    expect($order->status)->toBe(OrderStatus::Pending)
        ->and($order->settlement_due_on?->toDateString())->toBe('2026-11-19');

    // Unpaid on the event's first day: the order is overdue and the
    // existing cancellation of overdue transfers lists it before doors open.
    $this->travelTo(Carbon::parse('2026-11-20 08:00:00', 'Europe/Berlin'));

    $overdue = app(UnpaidOrderSelection::class)
        ->overdueBankTransfer(Order::withoutBrandScope()->where('brand_id', $brand->getKey()), [(string) $brand->getKey()])
        ->pluck('id')
        ->all();

    expect($overdue)->toBe([$order->getKey()]);
});

it('offers no transfer from the event\'s first day on: not on the cart page, not at the checkout, not on the pay page', function (): void {
    // 00:30 in Berlin on the 20th is 23:30 UTC on the 19th: the event's day
    // counts on the clock where the event is, not in UTC.
    [, $buyer, $cart, $transfer, $card] = pickupTransferCart('2026-11-20 00:30:00');

    expect(pickupTransferProviders($cart))->toBe([SettlementAccount::PROVIDER_STRIPE])
        ->and(app(OfferedSettlementAccounts::class)->fitsCart($transfer, $cart))->toBeFalse();

    $this->actingAs($buyer)->get('/cart')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->has('cart.accounts', 1)
            ->where('cart.accounts.0.provider', SettlementAccount::PROVIDER_STRIPE)
            ->where('cart.transferNotice', 'Bank transfer is not offered for this order: its goods are collected at the event, and a transfer could no longer be due by the day before it.'));

    expect(fn () => pickupTransferCheckout($cart, $transfer, $buyer))->toThrow(CartCheckoutRefusedException::class)
        ->and(Order::query()->count())->toBe(0);

    // An instant method still sells the drinks.
    $order = pickupTransferCheckout($cart->fresh(), $card, $buyer);

    expect(app(OfferedSettlementAccounts::class)->forOrder($order)->pluck('provider')->all())->toBe([SettlementAccount::PROVIDER_STRIPE])
        ->and(fn () => app(StartOrderPayment::class)->handle($order, $transfer))->toThrow(ValidationException::class);
});

it('offers no transfer for goods at an event whose start Commerce does not know', function (): void {
    [, , $cart, $transfer] = pickupTransferCart('2026-11-01 10:00:00', scheduled: false);

    expect(pickupTransferProviders($cart))->toBe([SettlementAccount::PROVIDER_STRIPE])
        ->and(app(OfferedSettlementAccounts::class)->fitsCart($transfer, $cart))->toBeFalse();
});

it('leaves the transfer of goods not collected at the event alone', function (): void {
    [, $buyer, $cart, $transfer] = pickupTransferCart('2026-11-20 12:00:00', type: FulfillmentType::Pickup);

    expect(pickupTransferProviders($cart))->toContain(SettlementAccount::PROVIDER_BANK_TRANSFER);

    $order = pickupTransferCheckout($cart, $transfer, $buyer);

    expect($order->settlement_due_on?->toDateString())->toBe('2026-12-04')
        ->and(app(PickupTransferLimits::class)->forOrder($order))->toBeNull();

    $this->actingAs($buyer)->get('/cart')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('cart.transferNotice', null));
});

it('reads the last due day off the event\'s own calendar, across the clock change', function (): void {
    $this->withBrand();
    $limits = app(PickupTransferLimits::class);

    $berlin = EventSchedule::factory()->startingAt('2026-03-29 01:30:00', 'Europe/Berlin')->create();
    $samoa = EventSchedule::factory()->startingAt('2026-11-20 06:00:00', 'Pacific/Apia')->create();

    // A start just after midnight on the day the clocks change, and one whose
    // day is already the 20th in Apia while it is still the 19th in UTC.
    expect($limits->forEvent((string) $berlin->brand_id, $berlin->event_id)->lastDueDay)->toBe('2026-03-28')
        ->and($limits->forEvent((string) $samoa->brand_id, $samoa->event_id)->lastDueDay)->toBe('2026-11-19');
});
