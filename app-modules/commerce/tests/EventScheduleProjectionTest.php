<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Commerce\Models\EventSchedule;
use Konventix\Event\Events\EventCancelled;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Platform\Models\Brand;

/**
 * F5c (D-COM-32, ADR-0004): Commerce keeps its own copy of when an event
 * starts — for the reminder the day before — fed by Event's contract events
 * only. Local helpers are prefixed `eventSchedule*`.
 */
function eventScheduleCreated(string $brandId, string $eventId, string $startsAt = '2026-11-20 16:00:00', string $timezone = 'Europe/Berlin'): void
{
    event(new EventCreated(
        eventId: $eventId,
        brandId: $brandId,
        slug: 'sx31',
        name: 'SX31',
        startsAt: $startsAt,
        endsAt: '2026-11-22 14:00:00',
        timezone: $timezone,
        predecessorEventId: null,
    ));
}

function eventScheduleRow(string $eventId): EventSchedule
{
    return EventSchedule::withoutBrandScope()->where('event_id', $eventId)->sole();
}

it('learns an event\'s name, start and zone from its creation', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    eventScheduleCreated($brand->getKey(), $eventId);

    $row = eventScheduleRow($eventId);

    expect($row->brand_id)->toBe($brand->getKey())
        ->and($row->name)->toBe('SX31')
        ->and($row->timezone)->toBe('Europe/Berlin')
        ->and($row->starts_at->format('Y-m-d H:i:s'))->toBe('2026-11-20 16:00:00')
        ->and($row->cancelled_at)->toBeNull()
        ->and($row->isKnown())->toBeTrue()
        // Stored as the organiser's wall clock (ADR-0027): 16:00 Berlin is 15:00 UTC.
        ->and($row->startsAtInstant()->utc()->format('Y-m-d H:i'))->toBe('2026-11-20 15:00');
});

it('follows a reschedule and a rename without erasing the other', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    eventScheduleCreated($brand->getKey(), $eventId);

    event(new EventRescheduled($eventId, '2026-11-21 10:30:00', '2026-11-22 14:00:00', 'America/New_York', $brand->getKey()));
    $afterReschedule = eventScheduleRow($eventId);

    expect($afterReschedule->name)->toBe('SX31')
        ->and($afterReschedule->timezone)->toBe('America/New_York')
        ->and($afterReschedule->starts_at->format('Y-m-d H:i:s'))->toBe('2026-11-21 10:30:00');

    event(new EventDetailsUpdated($eventId, $brand->getKey(), 'sx31-2026', 'SX31 Winter'));
    $afterRename = eventScheduleRow($eventId);

    expect($afterRename->name)->toBe('SX31 Winter')
        ->and($afterRename->starts_at->format('Y-m-d H:i:s'))->toBe('2026-11-21 10:30:00')
        ->and($afterRename->timezone)->toBe('America/New_York')
        ->and(EventSchedule::withoutBrandScope()->where('event_id', $eventId)->count())->toBe(1);
});

it('marks a cancelled event', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();
    eventScheduleCreated($brand->getKey(), $eventId);

    event(new EventCancelled($eventId, $brand->getKey(), 'weather', '2026-11-01T08:00:00+00:00'));

    expect(eventScheduleRow($eventId)->cancelled_at?->utc()->format('Y-m-d H:i'))->toBe('2026-11-01 08:00');
});

it('is built from a replay that names the schedule first', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    // `event:replay-details` re-emits the schedule, then the details.
    event(new EventRescheduled($eventId, '2026-11-20 16:00:00', '2026-11-22 14:00:00', 'Europe/Berlin', $brand->getKey()));
    expect(eventScheduleRow($eventId)->name)->toBeNull()
        ->and(eventScheduleRow($eventId)->isKnown())->toBeTrue();

    event(new EventDetailsUpdated($eventId, $brand->getKey(), 'sx31', 'SX31'));
    expect(eventScheduleRow($eventId)->name)->toBe('SX31');
});

it('ignores a reschedule that names no brand, and knows nothing from a name alone', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    event(new EventRescheduled($eventId, '2026-11-20 16:00:00', '2026-11-22 14:00:00', 'Europe/Berlin'));
    expect(EventSchedule::withoutBrandScope()->where('event_id', $eventId)->exists())->toBeFalse();

    event(new EventDetailsUpdated($eventId, $brand->getKey(), 'sx31', 'SX31'));
    $row = eventScheduleRow($eventId);

    expect($row->isKnown())->toBeFalse()
        ->and($row->startsAtInstant())->toBeNull();
});

it('is idempotent on a redelivery', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    eventScheduleCreated($brand->getKey(), $eventId);
    $updatedAt = eventScheduleRow($eventId)->updated_at;
    $this->travel(5)->minutes();
    eventScheduleCreated($brand->getKey(), $eventId);

    expect(EventSchedule::withoutBrandScope()->where('event_id', $eventId)->count())->toBe(1)
        ->and(eventScheduleRow($eventId)->updated_at->equalTo($updatedAt))->toBeTrue();
});

it('files each event under the brand its event names', function (): void {
    $brand = $this->withBrand();
    $other = Brand::factory()->create();
    $mine = (string) Str::ulid();
    $theirs = (string) Str::ulid();

    eventScheduleCreated($brand->getKey(), $mine);
    eventScheduleCreated($other->getKey(), $theirs);

    expect(eventScheduleRow($mine)->brand_id)->toBe($brand->getKey())
        ->and(eventScheduleRow($theirs)->brand_id)->toBe($other->getKey());
});
