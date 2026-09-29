<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\EntrantCountLadder;
use Konventix\Competition\Board\Estimation\ExpectedMaps;
use Konventix\Competition\Board\Estimation\PauseWindow;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\Estimation\RoundShape;
use Konventix\Competition\Board\Estimation\RoundShapeReader;
use Konventix\Competition\Board\Estimation\TurnaroundDefaults;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Enums\StageFormat;

/*
 * The board's pure estimation layer (board design §4.5, §5.1, §10): no
 * database, small fixtures, hand-derived expectations beside each assertion.
 */

it('expects maps per match by best-of: 1, 2.5, 4, 5.5, and (n+1)/2 + (n-1)/4 beyond', function (): void {
    expect(ExpectedMaps::forBestOf(1))->toBe(1.0)
        ->and(ExpectedMaps::forBestOf(3))->toBe(2.5)
        ->and(ExpectedMaps::forBestOf(5))->toBe(4.0)
        ->and(ExpectedMaps::forBestOf(7))->toBe(5.5)
        // 9: 10/2 + 8/4 = 7
        ->and(ExpectedMaps::forBestOf(9))->toBe(7.0)
        // An even best-of plays every map; nonsense reads as best-of-one.
        ->and(ExpectedMaps::forBestOf(2))->toBe(2.0)
        ->and(ExpectedMaps::forBestOf(0))->toBe(1.0);
});

it('sizes elimination rounds by their distance from the final', function (): void {
    expect(TurnaroundDefaults::forPosition(StageFormat::SingleElimination, 0))->toBe(['turnaround' => 75, 'reserve' => 20])
        ->and(TurnaroundDefaults::forPosition(StageFormat::SingleElimination, 1))->toBe(['turnaround' => 65, 'reserve' => 15])
        ->and(TurnaroundDefaults::forPosition(StageFormat::DoubleElimination, 2))->toBe(['turnaround' => 55, 'reserve' => 10])
        ->and(TurnaroundDefaults::forPosition(StageFormat::DoubleElimination, 5))->toBe(['turnaround' => 45, 'reserve' => 10]);
});

it('keeps swiss, round robin and group stages flat', function (): void {
    expect(TurnaroundDefaults::forPosition(StageFormat::Swiss, 0))->toBe(['turnaround' => 50, 'reserve' => 10])
        ->and(TurnaroundDefaults::forPosition(StageFormat::RoundRobin, 0))->toBe(['turnaround' => 45, 'reserve' => 10])
        ->and(TurnaroundDefaults::flatFor(StageFormat::GroupStage))->toBe(['turnaround' => 45, 'reserve' => 10]);
});

it('walks the entrant-count ladder in order', function (): void {
    // drawn > override > later stage's advance count > ready (signup closed) > max > registered > 8
    expect(EntrantCountLadder::resolve(13, 20, true, true, 9, 32, 11, null))->toBe(13)
        ->and(EntrantCountLadder::resolve(null, 20, true, true, 9, 32, 11, null))->toBe(20)
        ->and(EntrantCountLadder::resolve(null, null, false, true, 9, 32, 11, 4))->toBe(4)
        ->and(EntrantCountLadder::resolve(null, null, false, true, 9, 32, 11, null))->toBe(8)
        ->and(EntrantCountLadder::resolve(null, null, true, true, 9, 32, 11, null))->toBe(9)
        ->and(EntrantCountLadder::resolve(null, null, true, false, 9, 32, 11, null))->toBe(32)
        ->and(EntrantCountLadder::resolve(null, null, true, false, 9, null, 11, null))->toBe(11)
        ->and(EntrantCountLadder::resolve(null, null, true, false, 0, null, 0, null))->toBe(8);
});

function boardAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse($time, 'UTC');
}

function boardStop(string $from, string $to): PauseWindow
{
    return new PauseWindow(boardAt($from), boardAt($to), PauseKind::Stop);
}

function boardSlow(string $from, string $to, float $factor): PauseWindow
{
    return new PauseWindow(boardAt($from), boardAt($to), PauseKind::Slow, $factor);
}

it('runs progress on the wall clock when nothing pauses', function (): void {
    expect((new ProgressClock)->advance(boardAt('2026-11-20 18:00'), 90)->format('H:i'))->toBe('19:30');
});

it('lets the clock run and progress stand still inside a stop window', function (): void {
    $clock = new ProgressClock([boardStop('2026-11-20 19:00', '2026-11-20 20:00')]);

    // 60 minutes of progress to 19:00, the hour of the quiz, 30 more.
    expect($clock->advance(boardAt('2026-11-20 18:00'), 90)->format('H:i'))->toBe('20:30');
});

it('costs 1/factor minutes of clock per minute of progress in a slow window', function (): void {
    $clock = new ProgressClock([boardSlow('2026-11-20 22:00', '2026-11-21 08:00', 0.5)]);

    expect($clock->advance(boardAt('2026-11-20 22:00'), 60)->format('d H:i'))->toBe('21 00:00');
});

it('starts a round that would start inside a stop window at its end', function (): void {
    $clock = new ProgressClock([boardStop('2026-11-20 19:00', '2026-11-20 20:00')]);

    expect($clock->startAt(boardAt('2026-11-20 19:30'))->format('H:i'))->toBe('20:00')
        ->and($clock->startAt(boardAt('2026-11-20 18:30'))->format('H:i'))->toBe('18:30');
});

it('runs at the lowest rate in force where pauses overlap', function (): void {
    // The night at 0.5, a 30-minute all-visitor stop inside it.
    $clock = new ProgressClock([
        boardSlow('2026-11-20 22:00', '2026-11-21 08:00', 0.5),
        boardStop('2026-11-20 23:00', '2026-11-20 23:30'),
        boardSlow('2026-11-21 02:00', '2026-11-21 03:00', 0.25),
    ]);

    // 22:00–23:00 at 0.5 = 30; 23:00–23:30 stop; 30 more at 0.5 = 60 min → 00:30.
    expect($clock->advance(boardAt('2026-11-20 22:00'), 60)->format('d H:i'))->toBe('21 00:30')
        ->and($clock->rateAt(boardAt('2026-11-21 02:30')))->toBe(0.25)
        ->and($clock->activePauseAt(boardAt('2026-11-20 23:10'))?->kind)->toBe(PauseKind::Stop);
});

it('measures progress between two instants as the inverse of advance', function (): void {
    $clock = new ProgressClock([
        boardSlow('2026-11-20 22:00', '2026-11-21 08:00', 0.5),
        boardStop('2026-11-20 23:00', '2026-11-20 23:30'),
    ]);

    expect($clock->progressBetween(boardAt('2026-11-20 22:00'), boardAt('2026-11-21 00:30')))->toBe(60.0)
        ->and($clock->progressBetween(boardAt('2026-11-21 00:30'), boardAt('2026-11-20 22:00')))->toBe(0.0);
});

/** @return array<string, array{wave: int, matches: int, distance: int}> */
function boardShapes(StageFormat $format, int $entrants, array $settings = []): array
{
    $shapes = [];

    foreach (app(RoundShapeReader::class)->planned($format, $settings, $entrants) as $shape) {
        $shapes[$shape->key] = ['wave' => $shape->wave, 'matches' => $shape->matchCount, 'distance' => $shape->distanceFromFinal];
    }

    return $shapes;
}

it('reads single elimination of 8 and of 13 — byes excluded', function (): void {
    expect(boardShapes(StageFormat::SingleElimination, 8))->toBe([
        '|1' => ['wave' => 1, 'matches' => 4, 'distance' => 2],
        '|2' => ['wave' => 2, 'matches' => 2, 'distance' => 1],
        '|3' => ['wave' => 3, 'matches' => 1, 'distance' => 0],
    ]);

    // 13 in a bracket of 16: three byes leave five real first-round matches.
    expect(array_column(boardShapes(StageFormat::SingleElimination, 13), 'matches'))->toBe([5, 4, 2, 1]);
});

it('lays double elimination\'s losers rounds beside the winners rounds, grand final last', function (): void {
    $shapes = boardShapes(StageFormat::DoubleElimination, 8);
    $waves = array_map(fn (array $s): int => $s['wave'], $shapes);
    ksort($waves);

    expect($waves)->toBe([
        'grand_final|4' => 6, 'grand_final|5' => 7,
        'losers|1' => 2, 'losers|2' => 3, 'losers|3' => 4, 'losers|4' => 5,
        'winners|1' => 1, 'winners|2' => 2, 'winners|3' => 3,
    ])
        ->and($shapes['losers|1'])->toBe(['wave' => 2, 'matches' => 2, 'distance' => 3])
        ->and($shapes['grand_final|4']['distance'])->toBe(0);
});

it('reads round robin and collapses a group stage\'s groups into one round per number', function (): void {
    expect(array_column(boardShapes(StageFormat::RoundRobin, 8), 'matches'))->toBe([4, 4, 4, 4, 4, 4, 4]);

    $groups = app(RoundShapeReader::class)->planned(StageFormat::GroupStage, [], 8);

    expect(array_map(fn (RoundShape $s): string => $s->key, $groups))->toBe(['group|1', 'group|2', 'group|3'])
        ->and($groups[0]->matchCount)->toBe(4)
        ->and($groups[0]->brackets)->toBe(['group-A', 'group-B'])
        ->and($groups[0]->bracket)->toBe('group');
});

it('gives swiss ceil(log2 n) rounds of floor(n/2), or the configured total', function (): void {
    expect(array_column(boardShapes(StageFormat::Swiss, 8), 'matches'))->toBe([4, 4, 4])
        ->and(count(boardShapes(StageFormat::Swiss, 9)))->toBe(4)
        ->and(count(boardShapes(StageFormat::Swiss, 8, ['total_rounds' => 5])))->toBe(5);
});

it('has no rounds for a leaderboard or a field under two', function (): void {
    expect(boardShapes(StageFormat::Leaderboard, 12))->toBe([])
        ->and(boardShapes(StageFormat::SingleElimination, 1))->toBe([])
        ->and(boardShapes(StageFormat::SingleElimination, 0))->toBe([]);
});

it('reads a drawn stage from its real matches', function (): void {
    $shapes = app(RoundShapeReader::class)->drawn(StageFormat::SingleElimination, [], 3, [
        ['bracket' => null, 'round' => 1, 'bye' => true],
        ['bracket' => null, 'round' => 1, 'bye' => false],
        ['bracket' => null, 'round' => 2, 'bye' => false],
    ]);

    expect(array_map(fn (RoundShape $s): array => [$s->key, $s->matchCount], $shapes))->toBe([['|1', 1], ['|2', 1]]);
});
