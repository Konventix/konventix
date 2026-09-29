<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Competition\Models\EventSummary;
use Konventix\Event\Events\EventCreated;
use Konventix\Event\Events\EventRescheduled;

/**
 * Competition board §8.1: the summary keeps the event's start and end on
 * the organizer's wall clock (ADR-0027) and answers them as instants.
 */
it('projects the event times from EventCreated and answers them as instants', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    event(new EventCreated(
        eventId: $eventId,
        brandId: $brand->getKey(),
        slug: 'sxlan-27',
        name: 'SXLan 27',
        startsAt: '2026-11-20 18:00:00',
        endsAt: '2026-11-22 10:00:00',
        timezone: 'Europe/Berlin',
        predecessorEventId: null,
    ));

    $summary = EventSummary::withoutBrandScope()->where('event_id', $eventId)->firstOrFail();

    // Berlin is UTC+1 in November.
    expect($summary->starts_at)->toBe('2026-11-20 18:00:00')
        ->and($summary->ends_at)->toBe('2026-11-22 10:00:00')
        ->and($summary->startsAtInstant()?->toIso8601String())->toBe('2026-11-20T17:00:00+00:00')
        ->and($summary->endsAtInstant()?->toIso8601String())->toBe('2026-11-22T09:00:00+00:00');
});

it('moves the times on EventRescheduled, which is also the replay backfill', function (): void {
    $brand = $this->withBrand();
    $eventId = (string) Str::ulid();

    event(new EventRescheduled(
        eventId: $eventId,
        startsAt: '2026-11-21 12:00:00',
        endsAt: '2026-11-23 12:00:00',
        timezone: 'Europe/Berlin',
        brandId: $brand->getKey(),
    ));

    $summary = EventSummary::withoutBrandScope()->where('event_id', $eventId)->firstOrFail();

    expect($summary->starts_at)->toBe('2026-11-21 12:00:00')
        ->and($summary->endsAtInstant()?->toIso8601String())->toBe('2026-11-23T11:00:00+00:00');
});

it('answers null for a summary that has not heard the times yet', function (): void {
    $summary = new EventSummary(['event_id' => (string) Str::ulid()]);

    expect($summary->startsAtInstant())->toBeNull()
        ->and($summary->endsAtInstant())->toBeNull();
});
