<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Event\Events\EventAnnounced;
use Konventix\Event\Events\EventArchived;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventPublished;
use Konventix\Platform\Models\Brand;
use Konventix\Resources\Models\ResourceEventWindow;

/**
 * Whether an event may be named on a public page, as Resources knows it
 * (D-RES-07, ADR-0004): the projection of `Event::scopeListedPublicly()` that
 * `ProjectEventWindow` keeps from Event's contract events, as Registration's
 * `ProjectEventSummary` does for `/shop`.
 */
function listedEventIds(): array
{
    return ResourceEventWindow::withoutBrandScope()->listedPublicly()->pluck('event_id')->all();
}

it('starts every event unlisted: a window that was never told its visibility reads as not listed', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    $window = seatingProjectWindow($eventId, $brand->getKey());

    expect($window->visibility)->toBeNull()
        ->and($window->public_since)->toBeNull()
        ->and($window->archived_at)->toBeNull()
        ->and(listedEventIds())->not->toContain($eventId);
});

it('lists an event that is public and has left draft, whichever of the two comes first', function (): void {
    $brand = $this->withBrand();
    $visibleFirst = (string) Str::ulid();
    $announcedFirst = (string) Str::ulid();

    event(new EventCreated(eventId: $visibleFirst, brandId: $brand->getKey(), slug: 'a', name: 'A', startsAt: '2027-06-15 10:00:00', endsAt: '2027-06-17 18:00:00', timezone: 'Europe/Berlin', predecessorEventId: null, visibility: 'public'));
    expect(listedEventIds())->not->toContain($visibleFirst);
    event(new EventAnnounced(eventId: $visibleFirst, brandId: $brand->getKey(), announcedAt: now()->toIso8601String()));
    expect(listedEventIds())->toContain($visibleFirst);

    seatingProjectWindow($announcedFirst, $brand->getKey());
    event(new EventPublished(eventId: $announcedFirst, brandId: $brand->getKey(), publishedAt: now()->toIso8601String()));
    expect(listedEventIds())->not->toContain($announcedFirst);
    event(new EventDetailsUpdated(eventId: $announcedFirst, brandId: $brand->getKey(), slug: 'b', name: 'B', visibility: 'public'));
    expect(listedEventIds())->toContain($announcedFirst);
});

it('never lists an unlisted event, and drops an archived one', function (): void {
    $brand = $this->withBrand();
    $unlisted = (string) Str::ulid();
    $archived = (string) Str::ulid();

    seatingListPublicly($unlisted, $brand->getKey(), visibility: 'unlisted');
    seatingListPublicly($archived, $brand->getKey());
    expect(listedEventIds())->toContain($archived)->not->toContain($unlisted);

    event(new EventArchived(eventId: $archived, brandId: $brand->getKey(), archivedAt: now()->toIso8601String()));
    expect(listedEventIds())->not->toContain($archived);
});

it('keeps the visibility when a details update does not carry one, and changes it when it does', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    seatingListPublicly($eventId, $brand->getKey());

    event(new EventDetailsUpdated(eventId: $eventId, brandId: $brand->getKey(), slug: 'renamed', name: 'Renamed'));
    expect(listedEventIds())->toContain($eventId)
        ->and(ResourceEventWindow::forEvent($brand->getKey(), $eventId)->name)->toBe('Renamed');

    event(new EventDetailsUpdated(eventId: $eventId, brandId: $brand->getKey(), slug: 'renamed', name: 'Renamed', visibility: 'unlisted'));
    expect(listedEventIds())->not->toContain($eventId);
});

it('ignores a listing event for an event it has no window for, and one of another brand', function (): void {
    $brand = $this->withBrand();
    $unknown = (string) Str::ulid();

    event(new EventAnnounced(eventId: $unknown, brandId: $brand->getKey(), announcedAt: now()->toIso8601String()));

    expect(ResourceEventWindow::withoutBrandScope()->where('event_id', $unknown)->exists())->toBeFalse();

    $eventId = (string) Str::ulid();
    seatingProjectWindow($eventId, $brand->getKey());
    $other = Brand::factory()->withDomain('other-brand.test')->create();
    event(new EventAnnounced(eventId: $eventId, brandId: $other->getKey(), announcedAt: now()->toIso8601String()));

    expect(ResourceEventWindow::forEvent($brand->getKey(), $eventId)->public_since)->toBeNull();
});
