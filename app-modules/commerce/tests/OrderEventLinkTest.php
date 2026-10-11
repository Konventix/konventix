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
use Konventix\Commerce\Models\RegistrationEvent;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Orders\OrderEventLink;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Events\RegistrationSettlementRequested;
use Konventix\Registration\Events\RegistrationStandingAnnounced;
use Konventix\Registration\Events\RegistrationSubmitted;

/**
 * #359 (rulings R3, R7): `orders.event_id`, derived from the registration
 * lines' own references and Commerce's `commerce_registration_events` read
 * model — Commerce never reads Registration or Event tables (ADR-0004) nor
 * the `binding_context` bag (ADR-0066 D-CPL-06). Helper names prefixed `orderEventLink*` (process-global).
 */
function orderEventLinkBrand(Brand $brand): Brand
{
    $brand->operator()->associate(Operator::factory()->create())->save();

    return $brand;
}

function orderEventLinkKnow(Brand $brand, string $registrationId, string $eventId): void
{
    event(new RegistrationSubmitted(
        registrationId: $registrationId,
        registrationTypeId: (string) Str::ulid(),
        eventId: $eventId,
        brandId: $brand->getKey(),
        registrantUserId: (string) Str::ulid(),
        settlement: 'invoice',
        confirmationGate: 'none',
        submittedAt: now()->toIso8601String(),
    ));
}

function orderEventLinkPlaceLine(Brand $brand, string $payerId, string $eventId): string
{
    $registrationId = (string) Str::ulid();
    orderEventLinkKnow($brand, $registrationId, $eventId);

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
    orderEventLinkKnow($brand, $registrationId, $eventId);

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
        bindingContext: ['registration_id' => $registrationId],
    ));

    expect(Order::withoutBrandScope()->sole()->event_id)->toBe($eventId);
});

it('derives the link from the read model for the given registrations only', function (): void {
    $brand = $this->withBrand();
    [$r1, $r2, $r3, $unknown] = [(string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid(), (string) Str::ulid()];
    [$a, $b] = [(string) Str::ulid(), (string) Str::ulid()];
    orderEventLinkKnow($brand, $r1, $a);
    orderEventLinkKnow($brand, $r2, $a);
    orderEventLinkKnow($brand, $r3, $b);

    expect(OrderEventLink::eventIdFor([]))->toBeNull()
        ->and(OrderEventLink::eventIdFor([$r1, $r2, $r1]))->toBe($a)
        ->and(OrderEventLink::eventIdFor([$r1, $r3]))->toBeNull()
        ->and(OrderEventLink::eventIdFor([$r1, $unknown]))->toBeNull()
        ->and(OrderEventLink::eventIdFor([$r1, null]))->toBeNull();
});

it('leaves an order unlinked while the read model does not know its registration', function (): void {
    $brand = orderEventLinkBrand($this->withBrand());
    $payer = (string) User::factory()->create()->getKey();
    $registrationId = (string) Str::ulid();

    app(PlaceRegistrationLineInCart::class)->handle(
        brandId: $brand->getKey(),
        registrantUserId: $payer,
        registrationId: $registrationId,
        requestKey: $registrationId,
        lines: [['label' => 'Ticket', 'quantity' => 1, 'unit_amount_net' => '10.00', 'tax_class' => 'standard']],
        bindingContext: ['event_id' => (string) Str::ulid(), 'registration_id' => $registrationId],
    );

    // The bag names an event, but Commerce does not read it.
    expect(orderEventLinkCheckout($brand, $payer)->event_id)->toBeNull();
});

it('projects a registration to its event once, from submission and from the standing backfill', function (): void {
    $brand = $this->withBrand();
    $registrationId = (string) Str::ulid();
    $eventId = (string) Str::ulid();

    orderEventLinkKnow($brand, $registrationId, $eventId);
    orderEventLinkKnow($brand, $registrationId, $eventId);

    $row = RegistrationEvent::withoutBrandScope()->sole();
    expect($row->registration_id)->toBe($registrationId)
        ->and($row->event_id)->toBe($eventId)
        ->and($row->brand_id)->toBe($brand->getKey());

    $other = (string) Str::ulid();
    $standingOnly = (string) Str::ulid();
    event(new RegistrationStandingAnnounced($standingOnly, $other, $brand->getKey(), (string) Str::ulid(), true));
    event(new RegistrationStandingAnnounced($standingOnly, $other, $brand->getKey(), (string) Str::ulid(), false));

    expect(RegistrationEvent::withoutBrandScope()->count())->toBe(2)
        ->and(RegistrationEvent::withoutBrandScope()->where('registration_id', $standingOnly)->value('event_id'))->toBe($other);
});

it('backfills existing orders from their registration lines and leaves the rest null', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $known = fn (?string $event = null): string => tap((string) Str::ulid(), fn (string $id) => orderEventLinkKnow($brand, $id, $event ?? $eventId));
    $line = fn (Order $order, int $position, ?string $ref, string $kind = 'registration', ?array $bag = null) => OrderLine::factory()->forOrder($order)->create([
        'position' => $position, 'settles_kind' => $kind, 'settles_ref' => $ref, 'binding_context' => $bag,
    ]);

    $single = Order::factory()->create();
    $line($single, 1, $known());

    $multi = Order::factory()->create();
    $line($multi, 1, $known());
    $line($multi, 2, $known((string) Str::ulid()));

    $mixed = Order::factory()->create();
    $line($mixed, 1, $known());
    $line($mixed, 2, null, 'product');

    // Unknown registration, even though its bag names the event: never read.
    $unknown = Order::factory()->create();
    $line($unknown, 1, (string) Str::ulid(), 'registration', ['event_id' => $eventId]);

    $productOnly = Order::factory()->create();
    $line($productOnly, 1, null, 'product');

    DB::table('orders')->update(['event_id' => null]);

    $this->artisan('commerce:backfill-order-events', ['--chunk' => 2])->assertSuccessful();

    $event = fn (Order $order) => DB::table('orders')->where('id', $order->id)->value('event_id');

    expect($event($single))->toBe($eventId)
        ->and($event($mixed))->toBe($eventId)
        ->and($event($multi))->toBeNull()
        ->and($event($unknown))->toBeNull()
        ->and($event($productOnly))->toBeNull();

    // Idempotent: a re-run changes nothing, and never overwrites a set value.
    $other = (string) Str::ulid();
    DB::table('orders')->where('id', $single->id)->update(['event_id' => $other]);

    $this->artisan('commerce:backfill-order-events', ['--chunk' => 2])->assertSuccessful();

    expect($event($single))->toBe($other)
        ->and($event($mixed))->toBe($eventId)
        ->and($event($multi))->toBeNull();
});
