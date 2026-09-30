<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Konventix\Event\Events\EventDetailsUpdated;
use Konventix\Event\Events\EventRescheduled;
use Konventix\Event\Models\Event;
use Konventix\Sponsoring\Models\EventSummary;

/**
 * Sponsoring's copy of the event facts it needs (event sponsors design §3):
 * the name for the console header, the brand for the selection's check, and
 * the end for D-SPO-04. Projected from Event's contract events and never
 * gated on the module (Staffing's and Competition's rule): a brand that
 * switches Sponsoring on later already has its events. Times arrive as the
 * organizer's wall clock (ADR-0027) and are stored as UTC instants.
 */
it('projects name, zone and the window as UTC instants from EventCreated, with the module off', function (): void {
    $brand = $this->withBrand();

    $eventId = sponsoringEvent($brand, name: 'Wintercon');

    $summary = EventSummary::query()->where('event_id', $eventId)->firstOrFail();

    // Derivation: 10:00 and 18:00 Europe/Berlin in November (UTC+1).
    expect($summary->name)->toBe('Wintercon')
        ->and($summary->timezone)->toBe('Europe/Berlin')
        ->and($summary->starts_at?->toIso8601String())->toBe('2026-11-20T09:00:00+00:00')
        ->and($summary->ends_at?->toIso8601String())->toBe('2026-11-22T17:00:00+00:00');
});

it('renames on EventDetailsUpdated, moves on EventRescheduled and ignores a reschedule without a brand', function (): void {
    $brand = $this->withBrand();
    $eventId = sponsoringEvent($brand);

    event(new EventDetailsUpdated(eventId: $eventId, brandId: $brand->getKey(), slug: 'renamed', name: 'Renamed Con'));
    event(new EventRescheduled(eventId: $eventId, startsAt: '2026-12-04 10:00:00', endsAt: '2026-12-06 20:00:00', timezone: 'Europe/Berlin', brandId: $brand->getKey()));
    // No brand: no row could be created safely, so it changes nothing.
    event(new EventRescheduled(eventId: $eventId, startsAt: '2027-01-01 10:00:00', endsAt: '2027-01-02 10:00:00', timezone: 'Europe/Berlin'));

    $summary = EventSummary::query()->where('event_id', $eventId)->firstOrFail();

    // Derivation: 20:00 Europe/Berlin on 6 Dec is 19:00Z.
    expect($summary->name)->toBe('Renamed Con')
        ->and($summary->ends_at?->toIso8601String())->toBe('2026-12-06T19:00:00+00:00')
        ->and(EventSummary::query()->where('event_id', $eventId)->count())->toBe(1);
});

it('counts an event as ended from its end instant on, inclusive', function (): void {
    $brand = $this->withBrand();
    $summary = EventSummary::query()->where('event_id', sponsoringEvent($brand))->firstOrFail();

    // Derivation: ends_at is 2026-11-22 17:00:00Z; the instant itself counts.
    expect($summary->hasEndedAt(CarbonImmutable::parse('2026-11-22 16:59:59', 'UTC')))->toBeFalse()
        ->and($summary->hasEndedAt(CarbonImmutable::parse('2026-11-22 17:00:00', 'UTC')))->toBeTrue()
        ->and($summary->hasEndedAt(CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC')))->toBeTrue();

    $unscheduled = new EventSummary(['event_id' => (string) Str::ulid()]);

    expect($unscheduled->hasEndedAt(CarbonImmutable::parse('2099-01-01 00:00:00', 'UTC')))->toBeFalse();
});

it('fills a summary for an event that predates the table through event:replay-details', function (): void {
    $brand = $this->withBrand();

    // A factory row emits no contract event: the read model has never
    // heard of it, exactly like an event created before this deploy.
    $event = Event::factory()->create([
        'name' => 'Old Con',
        'starts_at' => '2026-10-02 10:00:00',
        'ends_at' => '2026-10-04 16:00:00',
        'timezone' => 'Europe/Berlin',
    ]);

    expect(EventSummary::query()->where('event_id', $event->getKey())->exists())->toBeFalse();

    $this->artisan('event:replay-details')->assertSuccessful();

    $summary = EventSummary::query()->where('event_id', $event->getKey())->firstOrFail();

    // Derivation: 16:00 Europe/Berlin on 4 Oct (CEST, UTC+2) is 14:00Z.
    expect($summary->brand_id)->toBe($brand->getKey())
        ->and($summary->name)->toBe('Old Con')
        ->and($summary->ends_at?->toIso8601String())->toBe('2026-10-04T14:00:00+00:00');
});
