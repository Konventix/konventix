<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Messaging\Notices\OnCallPlan;

/*
 * The on-call plan's two questions (#649 AP6, D-NTF-10/-11), asked of plain
 * values: who is on call at an instant, and where are the gaps. The zone is
 * Europe/Berlin throughout, so every instant below is written in UTC and the
 * local clock is named next to it.
 */

function onCallSlot(int $weekday, string $start, string $end, string $user): array
{
    return ['weekday' => $weekday, 'start' => OnCallPlan::seconds($start), 'end' => OnCallPlan::seconds($end), 'userId' => $user];
}

function onCallAt(string $utc): CarbonImmutable
{
    return CarbonImmutable::parse($utc, 'UTC');
}

it('reads a slot on its weekday between start and end, the end excluded', function (): void {
    // 2026-10-14 is a Wednesday (ISO 3).
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(3, '08:00', '18:00', 'p')], []);

    expect($plan->usersAt(onCallAt('2026-10-14 05:59:59')))->toBe([]) // 07:59:59 local
        ->and($plan->usersAt(onCallAt('2026-10-14 06:00:00')))->toBe(['p']) // 08:00 local
        ->and($plan->usersAt(onCallAt('2026-10-14 15:59:59')))->toBe(['p']) // 17:59:59 local
        ->and($plan->usersAt(onCallAt('2026-10-14 16:00:00')))->toBe([]) // 18:00 local
        ->and($plan->usersAt(onCallAt('2026-10-15 07:00:00')))->toBe([]); // Thursday
});

it('lets a slot run past midnight into the next weekday, a week round', function (): void {
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(7, '22:00', '06:00', 'night')], []);

    expect($plan->usersAt(onCallAt('2026-10-18 19:59:59')))->toBe([]) // Sunday 21:59:59
        ->and($plan->usersAt(onCallAt('2026-10-18 20:00:00')))->toBe(['night']) // Sunday 22:00
        ->and($plan->usersAt(onCallAt('2026-10-19 03:00:00')))->toBe(['night']) // Monday 05:00
        ->and($plan->usersAt(onCallAt('2026-10-19 04:00:00')))->toBe([]); // Monday 06:00
});

it('treats an end of 00:00 as the midnight that closes the day', function (): void {
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(3, '18:00', '00:00', 'p')], []);

    expect($plan->usersAt(onCallAt('2026-10-14 21:59:59')))->toBe(['p']) // 23:59:59
        ->and($plan->usersAt(onCallAt('2026-10-14 22:00:00')))->toBe([]); // Thursday 00:00
});

it('names several people when several slots run at once', function (): void {
    $plan = new OnCallPlan('Europe/Berlin', [
        onCallSlot(3, '08:00', '18:00', 'a'),
        onCallSlot(3, '12:00', '14:00', 'b'),
        onCallSlot(3, '12:00', '14:00', 'a'),
    ], []);

    expect($plan->usersAt(onCallAt('2026-10-14 10:30:00')))->toBe(['a', 'b']);
});

it('lets an override replace the pattern in its range, and an override with nobody is a gap', function (): void {
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(3, '00:00', '23:59', 'pattern')], [
        ['startsAt' => onCallAt('2026-10-14 08:00:00'), 'endsAt' => onCallAt('2026-10-14 10:00:00'), 'userId' => 'swap'],
        ['startsAt' => onCallAt('2026-10-14 10:00:00'), 'endsAt' => onCallAt('2026-10-14 12:00:00'), 'userId' => null],
        ['startsAt' => onCallAt('2026-10-14 11:00:00'), 'endsAt' => onCallAt('2026-10-14 13:00:00'), 'userId' => 'second'],
    ]);

    expect($plan->usersAt(onCallAt('2026-10-14 07:59:59')))->toBe(['pattern'])
        ->and($plan->usersAt(onCallAt('2026-10-14 08:00:00')))->toBe(['swap'])
        ->and($plan->usersAt(onCallAt('2026-10-14 10:00:00')))->toBe([])
        ->and($plan->overriddenAt(onCallAt('2026-10-14 10:00:00')))->toBeTrue()
        // Overlapping exceptions add up; the empty one adds nobody.
        ->and($plan->usersAt(onCallAt('2026-10-14 11:30:00')))->toBe(['second'])
        ->and($plan->usersAt(onCallAt('2026-10-14 13:00:00')))->toBe(['pattern'])
        ->and($plan->overriddenAt(onCallAt('2026-10-14 13:00:00')))->toBeFalse();
});

it('follows the wall clock over the night the clocks go back (2026-10-25)', function (): void {
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(6, '22:00', '06:00', 'night')], []);

    // Saturday 24th 22:00 CEST = 20:00 UTC; Sunday 06:00 CET = 05:00 UTC: nine hours.
    expect($plan->usersAt(onCallAt('2026-10-24 19:59:59')))->toBe([])
        ->and($plan->usersAt(onCallAt('2026-10-24 20:00:00')))->toBe(['night'])
        ->and($plan->usersAt(onCallAt('2026-10-25 04:59:59')))->toBe(['night'])
        ->and($plan->usersAt(onCallAt('2026-10-25 05:00:00')))->toBe([]);
});

it('follows the wall clock over the night the clocks go forward (2026-03-29)', function (): void {
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(6, '22:00', '06:00', 'night')], []);

    // Saturday 28th 22:00 CET = 21:00 UTC; Sunday 06:00 CEST = 04:00 UTC: seven hours.
    expect($plan->usersAt(onCallAt('2026-03-28 20:59:59')))->toBe([])
        ->and($plan->usersAt(onCallAt('2026-03-28 21:00:00')))->toBe(['night'])
        ->and($plan->usersAt(onCallAt('2026-03-29 03:59:59')))->toBe(['night'])
        ->and($plan->usersAt(onCallAt('2026-03-29 04:00:00')))->toBe([]);
});

it('finds the gaps of a week and merges neighbouring ones', function (): void {
    // Wednesday 08:00-18:00 only; asked from Wednesday 00:00 local for 7 days.
    $plan = new OnCallPlan('Europe/Berlin', [onCallSlot(3, '08:00', '18:00', 'p')], []);
    $from = onCallAt('2026-10-13 22:00:00'); // Wednesday 00:00 local

    $gaps = $plan->gaps($from, $from->addDays(7));

    expect($gaps)->toHaveCount(2)
        ->and($gaps[0][0]->toIso8601String())->toBe('2026-10-13T22:00:00+00:00')
        ->and($gaps[0][1]->toIso8601String())->toBe('2026-10-14T06:00:00+00:00')
        ->and($gaps[1][0]->toIso8601String())->toBe('2026-10-14T16:00:00+00:00')
        ->and($gaps[1][1]->toIso8601String())->toBe('2026-10-20T22:00:00+00:00');
});

it('reports no gap for a plan that covers the week round the clock, and a whole-week gap for an empty plan', function (): void {
    $covered = new OnCallPlan('Europe/Berlin', array_map(
        fn (int $weekday): array => onCallSlot($weekday, '00:00', '00:00', 'p'),
        [1, 2, 3, 4, 5, 6, 7],
    ), []);
    $from = onCallAt('2026-10-14 10:00:00');

    expect($covered->gaps($from, $from->addDays(7)))->toBe([])
        ->and((new OnCallPlan('Europe/Berlin', [], []))->gaps($from, $from->addDays(7)))->toHaveCount(1);
});

it('shows an override with nobody as a gap and an override with somebody as covering the hole', function (): void {
    $from = onCallAt('2026-10-14 10:00:00');
    $plan = new OnCallPlan('Europe/Berlin', array_map(
        fn (int $weekday): array => onCallSlot($weekday, '00:00', '00:00', 'p'),
        [1, 2, 3, 4, 5, 6, 7],
    ), [['startsAt' => onCallAt('2026-10-15 08:00:00'), 'endsAt' => onCallAt('2026-10-15 09:30:00'), 'userId' => null]]);

    $gaps = $plan->gaps($from, $from->addDays(7));

    expect($gaps)->toHaveCount(1)
        ->and($gaps[0][0]->toIso8601String())->toBe('2026-10-15T08:00:00+00:00')
        ->and($gaps[0][1]->toIso8601String())->toBe('2026-10-15T09:30:00+00:00');
});
