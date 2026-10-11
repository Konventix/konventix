<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Actions\PlaceRegistrationLineInCart;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\OrderEventLink;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Events\RegistrationSettlementRequested;

/**
 * #359 (ruling R3): `orders.event_id`, derived from the registration lines'
 * own `binding_context` — Commerce never reads Registration or Event tables
 * (ADR-0004). Helper names prefixed `orderEventLink*` (process-global).
 */
function orderEventLinkBrand(Brand $brand): Brand
{
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

function orderEventLinkPlaceLine(Brand $brand, string $payerId, string $eventId): string
{
    $registrationId = (string) Str::ulid();

    app(PlaceRegistrationLineInCart::class)->handle(
        brandId: $brand->getKey(),
        registrantUserId: $payerId,
        registrationId: $registrationId,
        requestKey: $registrationId,
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
        bindingContext: ['event_id' => $eventId, 'registration_id' => $registrationId],
    );

    return $registrationId;
}

function orderEventLinkCheckout(Brand $brand, string $payerId): Order
{
    $cart = Cart::withoutBrandScope()
        ->where('brand_id', $brand->getKey())
        ->where('payer_user_id', $payerId)
        ->sole();
    $account = SettlementAccount::factory()->create(['provider' => SettlementAccount::PROVIDER_NULL]);

    app(PlaceOrderFromCart::class)->handle(
        $cart,
        $account,
        fn (Order $order): string => 'https://example.test/orders/'.$order->getKey(),
        BillingPartyData::ofAccount('Payer', 'payer@example.test', null, null, null, null),
    );

    return Order::withoutBrandScope()->sole();
}

it('links a cart order whose registration lines share one event', function (): void {
    $brand = orderEventLinkBrand($this->withBrand());
    $payer = (string) User::factory()->create()->getKey();
    $eventId = (string) Str::ulid();

    orderEventLinkPlaceLine($brand, $payer, $eventId);
    orderEventLinkPlaceLine($brand, $payer, $eventId);

    expect(orderEventLinkCheckout($brand, $payer)->event_id)->toBe($eventId);
});

it('leaves a multi-event cart order unlinked', function (): void {
    $brand = orderEventLinkBrand($this->withBrand());
    $payer = (string) User::factory()->create()->getKey();

    orderEventLinkPlaceLine($brand, $payer, (string) Str::ulid());
    orderEventLinkPlaceLine($brand, $payer, (string) Str::ulid());

    expect(orderEventLinkCheckout($brand, $payer)->event_id)->toBeNull();
});

it('links a direct registration order to its event', function (): void {
    $brand = orderEventLinkBrand($this->withBrand());
    $registrationId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    event(new RegistrationSettlementRequested(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->getKey(),
        registrantUserId: (string) Str::ulid(),
        settlement: 'invoice',
        billingParty: [
            'organization_name' => null,
            'recipient_name' => 'Payer',
            'email' => 'payer@example.test',
            'address_line' => null,
            'postal_code' => null,
            'city' => null,
            'country_code' => null,
            'vat_id' => null,
        ],
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '100.00', 'tax_class' => 'standard']],
        priceDisplay: 'gross',
        termsDays: 14,
        requestedAt: now()->toIso8601String(),
        requestKey: $registrationId,
        bindingContext: ['event_id' => $eventId, 'registration_id' => $registrationId],
    ));

    expect(Order::withoutBrandScope()->sole()->event_id)->toBe($eventId);
});

it('derives the link from registration contexts only', function (): void {
    $a = (string) Str::ulid();
    $b = (string) Str::ulid();

    expect(OrderEventLink::eventIdFor([]))->toBeNull()
        ->and(OrderEventLink::eventIdFor([['event_id' => $a], ['event_id' => $a]]))->toBe($a)
        ->and(OrderEventLink::eventIdFor([['event_id' => $a], ['event_id' => $b]]))->toBeNull()
        ->and(OrderEventLink::eventIdFor([['event_id' => $a], null]))->toBeNull()
        ->and(OrderEventLink::eventIdFor([['event_id' => $a], []]))->toBeNull();
});

it('backfills existing orders from their registration lines and leaves the rest null', function (): void {
    $this->withBrand();
    $eventId = (string) Str::ulid();

    $single = Order::factory()->create();
    OrderLine::factory()->forOrder($single)->create(['position' => 1, 'settles_kind' => 'registration', 'binding_context' => ['event_id' => $eventId]]);

    $multi = Order::factory()->create();
    OrderLine::factory()->forOrder($multi)->create(['position' => 1, 'settles_kind' => 'registration', 'binding_context' => ['event_id' => $eventId]]);
    OrderLine::factory()->forOrder($multi)->create(['settles_kind' => 'registration', 'binding_context' => ['event_id' => (string) Str::ulid()], 'position' => 2]);

    $mixed = Order::factory()->create();
    OrderLine::factory()->forOrder($mixed)->create(['position' => 1, 'settles_kind' => 'registration', 'binding_context' => ['event_id' => $eventId]]);
    OrderLine::factory()->forOrder($mixed)->create(['position' => 2, 'settles_kind' => 'product']);

    $old = Order::factory()->create();
    OrderLine::factory()->forOrder($old)->create(['position' => 1, 'settles_kind' => 'registration', 'binding_context' => null]);

    $productOnly = Order::factory()->create();
    OrderLine::factory()->forOrder($productOnly)->create(['position' => 1, 'settles_kind' => 'product']);

    DB::table('orders')->update(['event_id' => null]);

    $this->artisan('commerce:backfill-order-events', ['--chunk' => 2])->assertSuccessful();

    $event = fn (Order $order) => DB::table('orders')->where('id', $order->id)->value('event_id');

    expect($event($single))->toBe($eventId)
        ->and($event($mixed))->toBe($eventId)
        ->and($event($multi))->toBeNull()
        ->and($event($old))->toBeNull()
        ->and($event($productOnly))->toBeNull();

    // Idempotent: a re-run changes nothing, and never overwrites a set value.
    $other = (string) Str::ulid();
    DB::table('orders')->where('id', $single->id)->update(['event_id' => $other]);

    $this->artisan('commerce:backfill-order-events', ['--chunk' => 2])->assertSuccessful();

    expect($event($single))->toBe($other)
        ->and($event($mixed))->toBe($eventId)
        ->and($event($multi))->toBeNull();
});
