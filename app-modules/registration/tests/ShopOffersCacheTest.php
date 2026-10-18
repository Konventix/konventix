<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Registration\Models\EventSummary;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\PublicOffers;
use Laravel\Pennant\Feature;

beforeEach(function (): void {
    config([
        'cache.stores.shop-offers-test' => ['driver' => 'array', 'serialize' => true],
        'cache.brand_store' => 'shop-offers-test',
    ]);
    app()->forgetScopedInstances();
});

function shopOffersNames(AssertableInertia $page): array
{
    $slot = collect($page->toArray()['props']['slots'])->firstWhere('component', 'registration/ShopOffers');

    return $slot === null ? [] : array_column($slot['props']['offers'], 'name');
}

it('serves the shop offers from the cache and sees a type edit on the next request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $event = Event::factory()->published()->create();
    EventSummary::query()->create([
        'event_id' => $event->getKey(), 'name' => 'Wintercon', 'slug' => 'wintercon',
        'visibility' => EventSummary::VISIBILITY_PUBLIC, 'public_since' => Carbon::now()->subWeek(),
    ]);
    $type = RegistrationType::factory()->forEvent($event->getKey())->create(['name' => 'Weekend Ticket']);

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => expect(shopOffersNames($page))->toBe(['Weekend Ticket']));

    app()->forgetScopedInstances();
    Feature::flushCache();
    $queries = queryBudgetQueries(fn () => $this->actingAs($user)->get('/shop')->assertOk());
    expect(count(array_filter($queries, fn (string $sql): bool => str_contains($sql, '"registration_types"'))))->toBe(0);

    $type->update(['name' => 'Renamed Ticket']);
    app()->forgetScopedInstances();
    Feature::flushCache();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => expect(shopOffersNames($page))->toBe(['Renamed Ticket']));
});

it('drops the offers of an event once its summary is archived', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $event = Event::factory()->published()->create();
    $summary = EventSummary::query()->create([
        'event_id' => $event->getKey(), 'name' => 'Wintercon', 'slug' => 'wintercon',
        'visibility' => EventSummary::VISIBILITY_PUBLIC, 'public_since' => Carbon::now()->subWeek(),
    ]);
    RegistrationType::factory()->forEvent($event->getKey())->create();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => expect(shopOffersNames($page))->toHaveCount(1));

    $summary->update(['archived_at' => now()]);
    app()->forgetScopedInstances();
    Feature::flushCache();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => expect(shopOffersNames($page))->toBe([]));
});

it('caps the offers TTL at the next sale start or end', function (): void {
    $this->freezeSecond();
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $starts = RegistrationType::factory()->forEvent($event->getKey())->create(['sales_start' => now()->addSeconds(90)]);
    $ends = RegistrationType::factory()->forEvent($event->getKey())->create(['sales_end' => now()->addSeconds(30)]);
    $plain = RegistrationType::factory()->forEvent($event->getKey())->create();

    expect(PublicOffers::ttlFor([$plain]))->toBe(600)
        ->and(PublicOffers::ttlFor([$plain, $starts]))->toBe(90)
        ->and(PublicOffers::ttlFor([$plain, $starts, $ends]))->toBe(30)
        ->and(PublicOffers::ttlFor([$starts], 20))->toBe(20);
});

it('shows a newly created registration type and event summary on the next request', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    $event = Event::factory()->published()->create();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => expect(shopOffersNames($page))->toBe([]));

    RegistrationType::factory()->forEvent($event->getKey())->create(['name' => 'Early Ticket']);
    EventSummary::query()->create([
        'event_id' => $event->getKey(), 'name' => 'Wintercon', 'slug' => 'wintercon',
        'visibility' => EventSummary::VISIBILITY_PUBLIC, 'public_since' => Carbon::now()->subWeek(),
    ]);
    app()->forgetScopedInstances();
    Feature::flushCache();

    $this->actingAs($user)->get('/shop')->assertInertia(fn (AssertableInertia $page) => expect(shopOffersNames($page))->toBe(['Early Ticket']));
});
