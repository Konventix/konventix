<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\PauseWindow;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\People\DemandSlicer;
use Konventix\Competition\Enums\PauseKind;

function demandAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-20 '.$time, 'UTC');
}

/** @return list<float> */
function demandColumn(array $boxes, string $column): array
{
    return array_map(fn (array $box): float => round($box[$column], 4), $boxes);
}

$round = fn (): array => [['startsAt' => demandAt('18:00'), 'endsAt' => demandAt('19:00'), 'participantMinutes' => 1200.0]];

it('spreads a round\'s participant-minutes evenly over its window', function () use ($round): void {
    $boxes = DemandSlicer::slice(demandAt('18:00'), demandAt('20:00'), 30, $round(), [], new ProgressClock);

    expect(demandColumn($boxes, 'demand'))->toBe([600.0, 600.0, 0.0, 0.0])
        ->and($boxes[1]['startsAt']->format('H:i'))->toBe('18:30');
});

it('zeroes a box inside a stop and scales one inside a slow pause', function () use ($round): void {
    $stop = new ProgressClock([new PauseWindow(demandAt('18:30'), demandAt('19:00'), PauseKind::Stop)]);
    $slow = new ProgressClock([new PauseWindow(demandAt('18:00'), demandAt('18:30'), PauseKind::Slow, 0.5)]);

    expect(demandColumn(DemandSlicer::slice(demandAt('18:00'), demandAt('20:00'), 30, $round(), [], $stop), 'demand'))->toBe([600.0, 0.0, 0.0, 0.0])
        ->and(DemandSlicer::slice(demandAt('18:00'), demandAt('20:00'), 30, $round(), [], $stop)[1]['pause'])->toBe(PauseKind::Stop)
        ->and(demandColumn(DemandSlicer::slice(demandAt('18:00'), demandAt('20:00'), 30, $round(), [], $slow), 'demand'))->toBe([300.0, 600.0, 0.0, 0.0]);
});

it('counts collision minutes for one person in two overlapping rounds, with the factor\'s floor', function () use ($round): void {
    $windows = ['anna' => [[demandAt('18:00'), demandAt('19:00')], [demandAt('18:30'), demandAt('19:30')]]];

    $boxes = DemandSlicer::slice(demandAt('18:00'), demandAt('20:00'), 30, $round(), $windows, new ProgressClock);

    // Overlap 18:30–19:00 falls in the second box: 30 minutes against 600 of demand.
    expect(demandColumn($boxes, 'collision'))->toBe([0.0, 30.0, 0.0, 0.0])
        ->and(demandColumn($boxes, 'collisionFactor'))->toBe([0.0, 0.05, 0.0, 0.0]);

    // No demand in the box: the denominator is 1.
    $alone = DemandSlicer::slice(demandAt('18:00'), demandAt('20:00'), 30, [], $windows, new ProgressClock);
    expect(demandColumn($alone, 'collisionFactor'))->toBe([0.0, 30.0, 0.0, 0.0]);
});
