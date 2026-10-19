<?php

declare(strict_types=1);

use Konventix\Event\Actions\SyncEventDays;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\EditableEventQuery;
use Konventix\Event\Queries\EditableVenueQuery;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Event\Queries\VenuesAdminQuery;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;

/**
 * Event's four console Queries (addendum §3.2, R19): each is behind its
 * capability and narrows the brand ids to the resolved console scope; an
 * empty list means the whole scope.
 */
it('refuses each console Query to a person without its capability', function (string $query): void {
    $this->actingAs(User::factory()->create());

    expect(fn () => app(ActionDispatcher::class)->query($query, []))->toThrow(AuthorizationDenied::class);
})->with([
    'events' => [EventsAdminQuery::class],
    'editable event' => [EditableEventQuery::class],
    'venues' => [VenuesAdminQuery::class],
    'editable venue' => [EditableVenueQuery::class],
]);

it('reads the events of the whole console scope for an empty brand list and narrows a given list', function (): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'event.view-events']);
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    $mine = Event::factory()->create(['name' => 'Alpha Con']);
    $this->withBrand($b);
    $theirs = Event::factory()->create(['name' => 'Beta Con']);
    eventConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(EventsAdminQuery::class, [])->pluck('id')->all())->toEqualCanonicalizing([$mine->id, $theirs->id])
        ->and($dispatcher->query(EventsAdminQuery::class, [(string) $a->getKey()])->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(EventsAdminQuery::class, [], 'beta')->pluck('id')->all())->toBe([$theirs->id]);
});

it('gives a brand user only the active brand, whatever list they pass', function (): void {
    [$operator] = eventsAdminOperator();
    $a = Brand::factory()->for($operator)->create();
    $b = Brand::factory()->for($operator)->create();
    $this->withBrand($a);
    $mine = Event::factory()->create();
    $mineVenue = Venue::factory()->create();
    $this->withBrand($b);
    Event::factory()->create();
    Venue::factory()->create();
    $user = brandConsoleUser($a, ['platform.access-admin', 'event.view-events', 'event.view-venues', 'event.update-event', 'event.manage-venues']);
    eventConsoleSignIn($operator, $user, (string) $a->getKey());
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(EventsAdminQuery::class, [])->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(EventsAdminQuery::class, [(string) $b->getKey()])->count())->toBe(0)
        ->and($dispatcher->query(EditableEventQuery::class, [(string) $b->getKey(), (string) $a->getKey()])->pluck('id')->all())->toBe([$mine->id])
        ->and($dispatcher->query(VenuesAdminQuery::class, [])->pluck('id')->all())->toBe([$mineVenue->id])
        ->and($dispatcher->query(EditableVenueQuery::class, [(string) $b->getKey()])->count())->toBe(0);
});

it('eager-loads the requested relations of the editable event and ignores unknown names', function (): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'event.update-event']);
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $event = Event::factory()->create();
    $assigned = Venue::factory()->create();
    $spare = Venue::factory()->create();
    $event->venues()->attach($assigned->getKey(), ['is_primary' => true, 'brand_id' => $brand->getKey()]);
    app(SyncEventDays::class)->handle($event, [['date' => '2027-05-14', 'label' => 'Day 1']]);
    eventConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    $found = $dispatcher->query(EditableEventQuery::class, [], ['days', 'venues', 'brandVenues', 'nonsense'])->whereKey($event->id)->firstOrFail();

    expect($found->relationLoaded('days'))->toBeTrue()
        ->and($found->days)->toHaveCount(1)
        ->and($found->venues->pluck('id')->all())->toBe([$assigned->id])
        ->and($found->venues->first()->pivot->is_primary)->toBeTrue()
        ->and($found->brandVenues->pluck('id')->all())->toEqualCanonicalizing([$assigned->id, $spare->id])
        ->and($found->relationLoaded('hubLayout'))->toBeFalse();
});

it('searches the venue list by name and city', function (): void {
    [$operator, $admin] = eventsAdminOperator(['platform.access-admin', 'event.view-venues']);
    $this->withBrand(Brand::factory()->for($operator)->create());
    $hall = Venue::factory()->create(['name' => 'Stadthalle', 'city' => 'Bremen']);
    Venue::factory()->create(['name' => 'Arena', 'city' => 'Hamburg']);
    eventConsoleSignIn($operator, $admin);
    $dispatcher = app(ActionDispatcher::class);

    expect($dispatcher->query(VenuesAdminQuery::class, [], 'halle')->pluck('id')->all())->toBe([$hall->id])
        ->and($dispatcher->query(VenuesAdminQuery::class, [], 'bremen')->pluck('id')->all())->toBe([$hall->id]);
});
