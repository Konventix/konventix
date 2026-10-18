<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Dashboard\NoEventTimeline;
use Konventix\Platform\Dashboard\TimelineEvent;

/**
 * R10 (ADR-0015 step 2): Platform's default timeline knows no events, so a
 * build without Event answers "nothing next, nothing before, nothing ended"
 * rather than failing; Event rebinds the contract (EventsTimelineTest).
 */
it('knows no events by default', function (): void {
    $timeline = new NoEventTimeline;
    $now = CarbonImmutable::parse('2026-11-20 12:00:00', 'UTC');

    expect($timeline->next('01JBRANDWITHNOEVENTS00000', $now))->toBeNull()
        ->and($timeline->previous('01JBRANDWITHNOEVENTS00000', '01JEVENTNOBODYKNOWS000000'))->toBeNull()
        ->and($timeline->endedBetween('01JBRANDWITHNOEVENTS00000', $now->subMonth(), $now))->toBe([]);
});

it('binds the contract so module code can ask without importing Event', function (): void {
    expect(app(EventTimeline::class))->toBeInstanceOf(EventTimeline::class);
});

it('carries an event as instants', function (): void {
    $event = new TimelineEvent(
        id: '01JEVENT00000000000000000A',
        brandId: '01JBRAND00000000000000000A',
        name: 'Winter LAN',
        startsAt: CarbonImmutable::parse('2026-11-20 09:00:00', 'UTC'),
        endsAt: CarbonImmutable::parse('2026-11-22 17:00:00', 'UTC'),
        running: true,
    );

    expect($event->id)->toBe('01JEVENT00000000000000000A')
        ->and($event->brandId)->toBe('01JBRAND00000000000000000A')
        ->and($event->name)->toBe('Winter LAN')
        ->and($event->startsAt->toIso8601String())->toBe('2026-11-20T09:00:00+00:00')
        ->and($event->endsAt->toIso8601String())->toBe('2026-11-22T17:00:00+00:00')
        ->and($event->running)->toBeTrue();
});
