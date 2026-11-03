<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Messaging\Notices\NoticeClock;

/**
 * The pure half of D-ESC-04, for every notice chain (#649 AP3; Support's
 * EscalationClockTest, ported): when is a stage due if the night does not
 * count. Berlin is the interesting zone because the last Sunday of October
 * (2026-10-25) repeats 02:00-03:00 during this release's life.
 */
function messagingNoticeClockWall(string $wall): CarbonImmutable
{
    return CarbonImmutable::parse($wall, 'Europe/Berlin');
}

it('adds the delay to a wall-clock start', function (string $from, int $minutes, bool $pause, string $expected): void {
    $due = NoticeClock::dueAt(messagingNoticeClockWall($from), $minutes, $pause, 'Europe/Berlin');

    expect($due->equalTo(messagingNoticeClockWall($expected)))->toBeTrue(
        "expected {$expected} Berlin, got ".$due->setTimezone('Europe/Berlin')->toDateTimeString(),
    );
})->with([
    'no pause adds plain minutes' => ['2026-10-14 10:00', 30, false, '2026-10-14 10:30'],
    'pause during the day changes nothing' => ['2026-10-14 10:00', 30, true, '2026-10-14 10:30'],
    'no pause counts straight through the night' => ['2026-10-14 21:30', 60, false, '2026-10-14 22:30'],
    'pause: the night is skipped' => ['2026-10-14 21:30', 60, true, '2026-10-15 08:30'],
    'pause: start inside the evening night' => ['2026-10-14 23:10', 30, true, '2026-10-15 08:30'],
    'pause: start in the small hours' => ['2026-10-14 03:00', 30, true, '2026-10-14 08:30'],
    'pause: landing exactly on 22:00 moves to the morning' => ['2026-10-14 21:00', 60, true, '2026-10-15 08:00'],
    'pause: starting exactly at 08:00 counts' => ['2026-10-14 08:00', 15, true, '2026-10-14 08:15'],
    'pause: zero minutes inside the night waits for the morning' => ['2026-10-14 23:00', 0, true, '2026-10-15 08:00'],
    'pause: three days of day windows (50 h of delay)' => ['2026-10-14 09:00', 3000, true, '2026-10-17 17:00'],
    'pause: a week of delay (168 h = 12 day windows)' => ['2026-10-14 09:00', 10080, true, '2026-10-26 09:00'],
    'pause across the autumn change (25 h day)' => ['2026-10-24 21:00', 600, true, '2026-10-25 17:00'],
    'pause on the autumn change day itself' => ['2026-10-25 20:00', 180, true, '2026-10-26 09:00'],
]);

it('counts real elapsed minutes over the autumn change when not paused', function (): void {
    // 22:30 UTC on the 24th is 00:30 CEST on the 25th; three real hours
    // later it is 01:30 UTC = 02:30 CET, because 02:00-03:00 happens twice.
    $due = NoticeClock::dueAt(CarbonImmutable::parse('2026-10-24 22:30:00', 'UTC'), 180, false, 'Europe/Berlin');

    expect($due->toIso8601String())->toBe('2026-10-25T01:30:00+00:00');
});

it('uses the zone it is given, not the application zone', function (): void {
    $from = CarbonImmutable::parse('2026-10-14 19:30:00', 'UTC');

    // Berlin is 21:30 CEST: 30 minutes to 22:00, 90 after 08:00 = 09:30 CEST.
    $berlin = NoticeClock::dueAt($from, 120, true, 'Europe/Berlin');
    // New York is 15:30 EDT: plain daytime, 17:30 EDT.
    $newYork = NoticeClock::dueAt($from, 120, true, 'America/New_York');
    $utc = NoticeClock::dueAt($from, 120, true, 'UTC');

    expect($berlin->toIso8601String())->toBe('2026-10-15T07:30:00+00:00')
        ->and($newYork->toIso8601String())->toBe('2026-10-14T21:30:00+00:00')
        ->and($utc->toIso8601String())->toBe('2026-10-14T21:30:00+00:00');
});

it('never lands inside the night, whatever the start hour or delay', function (): void {
    foreach (range(0, 23) as $hour) {
        foreach ([5, 59, 240, 1441, 10080] as $minutes) {
            $from = messagingNoticeClockWall(sprintf('2026-10-24 %02d:17', $hour));
            $local = NoticeClock::dueAt($from, $minutes, true, 'Europe/Berlin')->setTimezone('Europe/Berlin');

            expect($local->hour)->toBeGreaterThanOrEqual(8)->toBeLessThan(22);
        }
    }
});

it('never lands earlier than the plain delay', function (): void {
    $from = messagingNoticeClockWall('2026-10-14 21:30');

    expect(NoticeClock::dueAt($from, 60, true, 'Europe/Berlin')->greaterThanOrEqualTo($from->addMinutes(60)))->toBeTrue();
});

it('refuses a negative delay', function (): void {
    NoticeClock::dueAt(CarbonImmutable::now(), -1, true, 'UTC');
})->throws(InvalidArgumentException::class);
