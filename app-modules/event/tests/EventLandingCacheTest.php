<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\EventDay;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Models\MediaItem;

/**
 * The landing page's event-wide payload lives in the `event:{id}` cache
 * scope (0.24.2). Helper prefixed: Pest helpers are process-global.
 *
 * @param  list<string>  $queries
 */
function eventLandingQueriesTouching(array $queries, string $table): int
{
    return count(array_filter($queries, fn (string $q): bool => str_contains($q, '"'.$table.'"')));
}

it('serves days and venues of a warm landing page without reading their tables', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    EventDay::factory()->create(['event_id' => $event->getKey()]);
    $venue = Venue::factory()->create();
    $event->venues()->attach($venue->getKey(), ['is_primary' => true, 'brand_id' => $brand->getKey()]);

    queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());
    $warm = queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());

    expect(eventLandingQueriesTouching($warm, 'event_days'))->toBe(0)
        ->and(eventLandingQueriesTouching($warm, 'venues'))->toBe(0);
});

it('shows a changed day label, venue name and event name on the very next request', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create(['name' => 'Old']);
    $day = EventDay::factory()->create(['event_id' => $event->getKey(), 'label' => 'Before']);
    $venue = Venue::factory()->create(['name' => 'Old hall']);
    $event->venues()->attach($venue->getKey(), ['is_primary' => true, 'brand_id' => $brand->getKey()]);
    $this->get('/events/'.$event->slug)->assertOk();

    $day->update(['label' => 'After']);
    $venue->update(['name' => 'New hall']);
    $event->update(['name' => 'Renamed']);

    app()->forgetScopedInstances();
    $this->get('/events/'.$event->slug)->assertInertia(fn ($page) => $page
        ->where('days.0.label', 'After')
        ->where('venues.0.name', 'New hall')
        ->where('event.name', 'Renamed'));
});

it('picks up a new day and a newly assigned venue at once (create bumps)', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    $this->get('/events/'.$event->slug)->assertInertia(fn ($page) => $page->has('days', 0)->has('venues', 0));

    EventDay::factory()->create(['event_id' => $event->getKey()]);
    $event->venues()->attach(Venue::factory()->create()->getKey(), ['is_primary' => true, 'brand_id' => $brand->getKey()]);
    app()->forgetScopedInstances();

    $this->get('/events/'.$event->slug)->assertInertia(fn ($page) => $page->has('days', 1)->has('venues', 1));
});

it('drops a detached venue at once', function (): void {
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    $venue = Venue::factory()->create();
    $event->venues()->attach($venue->getKey(), ['is_primary' => true, 'brand_id' => $brand->getKey()]);
    $this->get('/events/'.$event->slug)->assertInertia(fn ($page) => $page->has('venues', 1));

    $event->venues()->detach($venue->getKey());
    app()->forgetScopedInstances();

    $this->get('/events/'.$event->slug)->assertInertia(fn ($page) => $page->has('venues', 0));
});

it('resolves every venue picture in one media query on a cold page', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    $event = Event::factory()->published()->create();
    foreach (range(1, 3) as $i) {
        $media = MediaItem::factory()->create(['brand_id' => $brand->getKey(), 'alt_text' => "Pic $i"]);
        $venue = Venue::factory()->create(['primary_media_id' => $media->getKey()]);
        $event->venues()->attach($venue->getKey(), ['is_primary' => $i === 1, 'brand_id' => $brand->getKey()]);
    }

    $queries = queryBudgetQueries(fn () => $this->get('/events/'.$event->slug)->assertOk());

    expect(eventLandingQueriesTouching($queries, 'media_items'))->toBeLessThanOrEqual(1);
});
