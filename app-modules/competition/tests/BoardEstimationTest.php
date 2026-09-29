<?php

declare(strict_types=1);

use Konventix\Competition\Board\Estimation\EntrantCountLadder;
use Konventix\Competition\Board\Estimation\ExpectedMaps;
use Konventix\Competition\Board\Estimation\TurnaroundDefaults;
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
