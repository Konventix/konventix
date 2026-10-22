<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Commerce\Actions\AddProductToCart;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Actions\PlaceOrderFromCart;
use Konventix\Commerce\Enums\FulfillmentRefusal;
use Konventix\Commerce\Enums\FulfillmentType;
use Konventix\Commerce\Exceptions\FulfillmentRefusedException;
use Konventix\Commerce\Fulfillment\PickupPoints;
use Konventix\Commerce\Models\EventStation;
use Konventix\Commerce\Models\Order;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Actions\UnpublishPlan;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Events\StationChanged;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\Station;

/**
 * F5b (D-COM-25, ADR-0086 point 4, ADR-0087 point 3): Commerce keeps its own
 * read model of the stations on the events' hall plans, fed by Resources'
 * `StationChanged` only, and resolves an event's pickup point from it: the
 * one station of type `pickup` that is published, active and not removed.
 * None or several leave the event without one, and `pickup_at_event` goods
 * cannot be bought then. Local helpers are prefixed `pickupPointTest*`.
 */
function pickupPointTestStation(string $brandId, string $eventId, array $overrides = []): StationChanged
{
    $fields = array_merge([
        'stationId' => (string) Str::ulid(),
        'planId' => (string) Str::ulid(),
        'eventId' => $eventId,
        'brandId' => $brandId,
        'name' => 'Infopoint',
        'type' => 'pickup',
        'active' => true,
        'published' => true,
        'removed' => false,
    ], $overrides);

    return new StationChanged(...$fields);
}

it('takes the same station announced again, even under another brand, without a second row', function (): void {
    $brand = fulfillmentBrand();
    $other = Brand::factory()->create();
    $eventId = (string) Str::ulid();
    $first = pickupPointTestStation($brand->getKey(), $eventId);

    event($first);
    event($first);
    // A replay or a fixture names the station for another brand: the station
    // id is the key, the latest announcement stands.
    event(pickupPointTestStation($other->getKey(), $eventId, ['stationId' => $first->stationId, 'name' => 'Moved']));

    $row = EventStation::withoutBrandScope()->sole();

    expect($row->station_id)->toBe($first->stationId)
        ->and($row->brand_id)->toBe($other->getKey())
        ->and($row->name)->toBe('Moved');
});

it('projects a station from StationChanged, with its brand from the payload', function (): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();
    $changed = pickupPointTestStation($brand->getKey(), $eventId, ['name' => 'Getränkeausgabe']);

    // On the admin host no brand resolves; the listener must not need one.
    app(BrandContext::class)->forget();
    event($changed);

    $row = EventStation::withoutBrandScope()->sole();

    expect($row->station_id)->toBe($changed->stationId)
        ->and($row->brand_id)->toBe($brand->getKey())
        ->and($row->event_id)->toBe($eventId)
        ->and($row->plan_id)->toBe($changed->planId)
        ->and($row->name)->toBe('Getränkeausgabe')
        ->and($row->type)->toBe('pickup')
        ->and($row->active)->toBeTrue()
        ->and($row->published)->toBeTrue()
        ->and($row->removed)->toBeFalse();
});

it('keeps one row per station and follows its last standing', function (): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();
    $stationId = (string) Str::ulid();

    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId]));
    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId, 'name' => 'Bar', 'active' => false]));
    // A redelivery changes nothing.
    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId, 'name' => 'Bar', 'active' => false]));

    $row = EventStation::withoutBrandScope()->sole();

    expect($row->name)->toBe('Bar')
        ->and($row->active)->toBeFalse();
});

it('resolves the pickup point of an event', function (array $stations, ?string $expected, string $state): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();

    foreach ($stations as $overrides) {
        event(pickupPointTestStation($brand->getKey(), $eventId, $overrides));
    }

    $resolution = app(PickupPoints::class)->forEvent($brand->getKey(), $eventId);

    expect($resolution->name())->toBe($expected)
        ->and(match (true) {
            $resolution->isResolved() => 'one',
            $resolution->isAmbiguous() => 'several',
            default => 'none',
        })->toBe($state);
})->with([
    'no station at all' => [[], null, 'none'],
    'one pickup station' => [[['name' => 'Infopoint']], 'Infopoint', 'one'],
    'two pickup stations' => [[['name' => 'Infopoint'], ['name' => 'Bar']], null, 'several'],
    'one switched off' => [[['active' => false]], null, 'none'],
    'one removed from the plan' => [[['removed' => true]], null, 'none'],
    'one on a plan not yet published' => [[['published' => false]], null, 'none'],
    'one of another type' => [[['type' => 'checkin']], null, 'none'],
    'one active beside one switched off' => [[['name' => 'Infopoint'], ['name' => 'Bar', 'active' => false]], 'Infopoint', 'one'],
    'one beside a removed one' => [[['name' => 'Infopoint'], ['name' => 'Alt', 'removed' => true]], 'Infopoint', 'one'],
]);

it('looks at the event and the brand asked about only', function (): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();
    event(pickupPointTestStation($brand->getKey(), (string) Str::ulid()));
    event(pickupPointTestStation(Brand::factory()->create()->getKey(), $eventId));

    expect(app(PickupPoints::class)->forEvent($brand->getKey(), $eventId)->isMissing())->toBeTrue();
});

it('follows a station retyped away from pickup', function (): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();
    $stationId = (string) Str::ulid();

    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId]));
    expect(app(PickupPoints::class)->forEvent($brand->getKey(), $eventId)->isResolved())->toBeTrue();

    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId, 'type' => 'coffee_bar']));
    expect(app(PickupPoints::class)->forEvent($brand->getKey(), $eventId)->isMissing())->toBeTrue();
});

it('learns the stations drawn before it listened from resources:replay-stations', function (): void {
    $brand = fulfillmentBrand();
    $plan = Plan::factory()->create(['published_at' => now()]);
    $pickup = Station::factory()->forPlan($plan)->ofType(StationType::Pickup)->published()->create(['name' => 'Infopoint']);
    Station::factory()->forPlan($plan)->ofType(StationType::Checkin)->published()->create();

    expect(EventStation::withoutBrandScope()->count())->toBe(0);

    $this->artisan('resources:replay-stations')->assertSuccessful();

    expect(EventStation::withoutBrandScope()->count())->toBe(2)
        ->and(app(PickupPoints::class)->forEvent($brand->getKey(), $plan->event_id)->stationId())->toBe($pickup->getKey());

    // A second replay changes nothing.
    $this->artisan('resources:replay-stations')->assertSuccessful();

    expect(EventStation::withoutBrandScope()->count())->toBe(2);
});

it('follows a pickup station drawn, published and withdrawn on the real hall plan', function (): void {
    $brand = fulfillmentBrand();
    $eventId = seatingEvent($brand);
    $plan = seatingPlan($eventId);

    seatingSave($plan, seatingDocument([seatingStation('Getränke', ['stationType' => 'pickup'])]));
    expect(app(PickupPoints::class)->forEvent($brand->getKey(), $eventId)->isMissing())->toBeTrue();

    app(PublishPlan::class)->handle($plan->fresh());
    expect(app(PickupPoints::class)->forEvent($brand->getKey(), $eventId)->name())->toBe('Getränke');

    app(UnpublishPlan::class)->handle($plan->fresh());
    expect(app(PickupPoints::class)->forEvent($brand->getKey(), $eventId)->isMissing())->toBeTrue();
});

it('refuses pickup goods while their event has no pickup point, or several', function (int $points): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();
    $buyer = User::factory()->create();
    fulfillmentTicket($eventId, (string) $buyer->getKey());

    for ($i = 0; $i < $points; $i++) {
        fulfillmentPickupPoint($eventId, "Point {$i}");
    }

    $variant = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId);
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());

    expect(fn () => app(AddProductToCart::class)->handle($cart, $variant, 1))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::NoPickupPoint)
            ->and($e->getMessage())->toContain('no pickup point'));
})->with(['none' => 0, 'several' => 2]);

it('refuses the checkout when the pickup point went while the goods sat in the cart', function (): void {
    $brand = fulfillmentBrand();
    [$eventId, $buyer, , $variant] = fulfillmentPickupAtEvent();
    $cart = app(OpenCart::class)->handle($brand->getKey(), $buyer->getKey());
    app(AddProductToCart::class)->handle($cart, $variant, 1);

    // The organiser drew a second one: until one goes, there is none.
    fulfillmentPickupPoint($eventId, 'Second desk');

    expect(fn () => app(PlaceOrderFromCart::class)->handle($cart->fresh(), cartCheckoutAccount(), cartCheckoutReturnUrl(), cartCheckoutBillingParty($buyer)))
        ->toThrow(fn (FulfillmentRefusedException $e) => expect($e->reason)->toBe(FulfillmentRefusal::NoPickupPoint));

    expect(Order::query()->count())->toBe(0);
});

it('shows the pickup point in the shop, and no longer once it is gone', function (): void {
    $brand = fulfillmentBrand();
    $eventId = (string) Str::ulid();
    $stationId = (string) Str::ulid();
    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId, 'name' => 'Infopoint']));
    fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId);

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.0.fulfillmentType', 'pickup_at_event')
            ->where('products.0.pickupPointName', 'Infopoint')
            ->where('products.0.pickupPointMissing', false));

    // The projection bumps the cached shop.
    event(pickupPointTestStation($brand->getKey(), $eventId, ['stationId' => $stationId, 'name' => 'Infopoint', 'active' => false]));

    $this->get('/shop')
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('products.0.pickupPointName', null)
            ->where('products.0.pickupPointMissing', true));
});

it('warns in the product editor when the chosen event has several pickup points', function (): void {
    [$operator, $admin] = commerceOperator(['platform.access-admin', 'commerce.view-products', 'commerce.manage-products']);
    $brand = test()->withBrand(Brand::factory()->for($operator)->create());
    $eventId = (string) Str::ulid();
    fulfillmentPickupPoint($eventId, 'Infopoint');
    fulfillmentPickupPoint($eventId, 'Bar');
    $product = fulfillmentVariant(FulfillmentType::PickupAtEvent, $eventId)->product;

    // The editor reads the brand's events from the platform's event sources;
    // this stands in for the module that owns events (as ProductAdminTest).
    app(ConsoleEventSources::class)->add(
        static fn (?string $brandId): array => [['id' => $eventId, 'name' => 'SX31', 'brandId' => $brand->getKey()]],
    );

    $this->actingAs($admin)
        ->get("http://{$operator->admin_host}/admin/products/{$product->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/products/Edit')
            ->where('product.fulfillmentType', 'pickup_at_event')
            ->where('pickupPoints', fn ($points): bool => collect($points)->contains(
                fn (array $point): bool => $point['eventId'] === $eventId && $point['state'] === 'several' && $point['names'] === ['Bar', 'Infopoint'],
            )));
});
