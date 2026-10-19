<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Platform\Dashboard\TimelineEvent;

/**
 * `TimelineEvent::daysToStart()` (step-3 addendum §4): calendar days from the
 * local day of `$now` to the local day of the start, in the zone asked for,
 * never negative. The Registration sales curve and the Event "next event"
 * card both answer it.
 */
function timelineEventStartingAt(string $startsAtUtc): TimelineEvent
{
    $start = CarbonImmutable::parse($startsAtUtc, 'UTC');

    return new TimelineEvent(
        id: '01TIMELINEEVENT00000000000',
        brandId: '01TIMELINEBRAND000000000000',
        name: 'SXLan',
        startsAt: $start,
        endsAt: $start->addDays(2),
        running: false,
    );
}

it('answers 0 on the start day and counts whole calendar days before it', function (): void {
    $event = timelineEventStartingAt('2027-05-14 16:00:00');

    expect($event->daysToStart(CarbonImmutable::parse('2027-05-14 06:00:00', 'UTC'), 'Europe/Berlin'))->toBe(0)
        ->and($event->daysToStart(CarbonImmutable::parse('2027-05-13 23:30:00', 'UTC'), 'UTC'))->toBe(1)
        ->and($event->daysToStart(CarbonImmutable::parse('2027-05-04 12:00:00', 'UTC'), 'Europe/Berlin'))->toBe(10);
});

it('counts in the zone asked for, not in UTC', function (): void {
    // 00:30 on the 14th in Berlin is still the 13th in UTC.
    $now = CarbonImmutable::parse('2027-05-13 22:30:00', 'UTC');
    $event = timelineEventStartingAt('2027-05-14 10:00:00');

    expect($event->daysToStart($now, 'UTC'))->toBe(1)
        ->and($event->daysToStart($now, 'Europe/Berlin'))->toBe(0);
});

it('counts a daylight-saving day as one calendar day, not as 23 hours', function (): void {
    // Europe/Berlin springs forward on 2027-03-28: 47 real hours, 2 calendar days.
    $event = timelineEventStartingAt('2027-03-29 10:00:00');

    expect($event->daysToStart(CarbonImmutable::parse('2027-03-27 11:00:00', 'UTC'), 'Europe/Berlin'))->toBe(2);
});

it('never answers a negative number for an event that has started', function (): void {
    $event = timelineEventStartingAt('2027-05-10 10:00:00');

    expect($event->daysToStart(CarbonImmutable::parse('2027-05-14 12:00:00', 'UTC'), 'Europe/Berlin'))->toBe(0);
});
