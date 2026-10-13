<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Registration\Blocks\TicketsForEventBlock;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\PublicOffers;

function eventLandingOfferNames(AssertableInertia $page): array
{
    $slot = collect($page->toArray()['props']['slots'])->firstWhere('component', 'registration/EventOffers');

    return array_column($slot['props']['offers'], 'name');
}

it('caches the offers and shows a renamed or new type on the next request', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $type = RegistrationType::factory()->forEvent($event->getKey())->create(['name' => 'Weekend']);

    queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());
    $warm = queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());
    expect(count(array_filter($warm, fn (string $q): bool => str_contains($q, '"registration_types"'))))->toBe(0);

    $type->update(['name' => 'Weekend Plus']);
    app()->forgetScopedInstances();
    $this->get('/events/'.$event->slug)->assertInertia(fn (AssertableInertia $page) => expect(eventLandingOfferNames($page))->toBe(['Weekend Plus']));

    RegistrationType::factory()->forEvent($event->getKey())->create(['name' => 'Zeta']);
    app()->forgetScopedInstances();
    $this->get('/events/'.$event->slug)->assertInertia(fn (AssertableInertia $page) => expect(eventLandingOfferNames($page))->toBe(['Weekend Plus', 'Zeta']));
});

it('ends the cached offers at the next sale start', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    $type = RegistrationType::factory()->forEvent($event->getKey())->create(['sales_start' => now()->addSeconds(20)]);

    expect(PublicOffers::ttlFor([$type], 600))->toBeLessThanOrEqual(20)->and(PublicOffers::ttlFor([], 60))->toBe(60);
});

it('serves the same cached offers to two signed-in visitors without leaking either one\'s state', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    RegistrationType::factory()->forEvent($event->getKey())->create(['name' => 'Weekend']);
    $ada = User::factory()->create();
    $bob = User::factory()->create();

    $first = $this->actingAs($ada)->get('/events/'.$event->slug)->assertOk()->viewData('page')['props'];
    app()->forgetScopedInstances();
    auth()->forgetGuards();
    $second = $this->actingAs($bob)->get('/events/'.$event->slug)->assertOk()->viewData('page')['props'];

    $offers = fn (array $props): array => collect($props['slots'])->firstWhere('component', 'registration/EventOffers')['props']['offers'];
    expect($offers($second))->toBe($offers($first))
        ->and(json_encode($second))->not->toContain($ada->email)
        ->and(json_encode($first))->not->toContain($bob->email);
});

it('limits a cached tickets block to the next sale start of its event', function (): void {
    $this->withBrand();
    $event = Event::factory()->published()->create();
    RegistrationType::factory()->forEvent($event->getKey())->create(['sales_start' => now()->addSeconds(20)]);
    $block = new TicketsForEventBlock;

    expect($block->cacheTtlFor(['eventId' => $event->getKey(), 'heading' => null], 60))->toBeLessThanOrEqual(20)
        ->and($block->cacheTtlFor(['eventId' => '01K00000000000000000000009', 'heading' => null], 60))->toBe(60);
});
