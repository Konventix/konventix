<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\PauseWindow;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\Estimation\RoundShapeReader;
use Konventix\Competition\Board\Estimation\StageEstimate;
use Konventix\Competition\Board\Estimation\StageEstimator;
use Konventix\Competition\Board\Estimation\StagePlanInput;
use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Board\Reconciliation\StageReconciler;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Competition\Enums\StageFormat;

/*
 * Reconciliation (board design §5.2): SE of 8 at the default turnarounds —
 * round 1 18:00–19:05 (55+10), round 2 19:05–20:25 (65+15), final
 * 20:25–22:00 (75+20). Hand-derived expectations beside each assertion.
 */

function reconAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-20 '.$time, 'UTC');
}

function reconEstimate(int $entrants = 8, array $pauses = []): StageEstimate
{
    return app(StageEstimator::class)->estimate(
        'stage', StageFormat::SingleElimination,
        app(RoundShapeReader::class)->planned(StageFormat::SingleElimination, [], $entrants),
        1, 30, new StagePlanInput(45, 10), reconAt('18:00'), new ProgressClock($pauses), $entrants,
    );
}

function reconFact(string $key, MatchState $state, ?string $started = null, ?string $finished = null, int $score = 1): MatchFact
{
    static $n = 0;

    return new MatchFact(
        matchId: 'm'.(++$n),
        roundKey: $key,
        state: $state,
        isBye: false,
        startedAt: $started === null ? null : reconAt($started),
        scheduledAt: null,
        finishedAt: $finished === null ? null : reconAt($finished),
        scoreSum: $state === MatchState::Finished ? $score : 0,
    );
}

/** Round 1 of SE 8 finished 18:00–$end, round 2 open, the final open. */
function reconRoundOneDone(string $end): array
{
    return [
        reconFact('|1', MatchState::Finished, '18:00', '18:40'),
        reconFact('|1', MatchState::Finished, '18:00', '18:50'),
        reconFact('|1', MatchState::Finished, '18:00', '18:55'),
        reconFact('|1', MatchState::Finished, '18:00', $end),
        reconFact('|2', MatchState::Pending),
        reconFact('|2', MatchState::Pending),
        reconFact('|3', MatchState::Pending),
    ];
}

it('keeps a stage that has not started on its estimate', function (): void {
    $projection = app(StageReconciler::class)->reconcile(reconEstimate(), [], new ProgressClock, reconAt('12:00'), true);

    expect($projection->projectedEndsAt->format('H:i'))->toBe('22:00')
        ->and($projection->calibration)->toBe(1.0)
        ->and($projection->done)->toBeFalse();
});

it('gives a finished round its actual span and keeps the planned one beside it', function (): void {
    $projection = app(StageReconciler::class)->reconcile(reconEstimate(), reconRoundOneDone('19:00'), new ProgressClock, reconAt('19:00'), false);
    $first = $projection->rounds[0];

    expect([$first->actualStartsAt?->format('H:i'), $first->actualEndsAt?->format('H:i'), $first->finished])->toBe(['18:00', '19:00', true])
        ->and($first->estimate->plannedEndsAt->format('H:i'))->toBe('19:05');
});

it('slides the later rounds by the delay and re-lays them through a pause', function (): void {
    // Round 1 ends 20:00 (planned 19:05). Round 2 is current: 20:00 + 80 = 21:20
    // (now 20:00 + 65 × 1.0 remaining = 21:05 is earlier). The final starts
    // 21:20, runs 10 minutes to the 21:30 stop, waits an hour, 85 more: 23:55.
    $clock = new ProgressClock([new PauseWindow(reconAt('21:30'), reconAt('22:30'), PauseKind::Stop)]);
    $projection = app(StageReconciler::class)->reconcile(reconEstimate(8, $clock->pauses()), reconRoundOneDone('20:00'), $clock, reconAt('20:00'), false);

    expect($projection->rounds[1]->current)->toBeTrue()
        ->and($projection->rounds[1]->projectedEndsAt->format('H:i'))->toBe('21:20')
        ->and($projection->rounds[2]->projectedStartsAt->format('H:i'))->toBe('21:20')
        ->and($projection->projectedEndsAt->format('H:i'))->toBe('23:55');
});

it('never projects an open round\'s end before now', function (): void {
    // Round 2 live since 19:05, one match finished; at 23:00 it is far late.
    // Remaining share: one finished (1 map done), one live (half) → 0.25 open
    // of 2 maps; 23:00 + 0.25 × 65 = 23:16:15.
    $facts = [
        ...array_slice(reconRoundOneDone('19:05'), 0, 4),
        reconFact('|2', MatchState::Finished, '19:05', '19:50'),
        reconFact('|2', MatchState::Live, '19:05'),
        reconFact('|3', MatchState::Pending),
    ];

    $projection = app(StageReconciler::class)->reconcile(reconEstimate(), $facts, new ProgressClock, reconAt('23:00'), false);

    expect($projection->rounds[1]->projectedEndsAt->format('H:i:s'))->toBe('23:16:15')
        ->and($projection->playableSince?->format('H:i'))->toBe('19:05')
        ->and($projection->lastResultAt?->format('H:i'))->toBe('19:50');
});

it('calibrates by the map-weighted ratio of actual to planned turnaround, clamped', function (): void {
    // Round 1: 4 maps, 110 of 55 minutes → 2.0. Round 2: 2 maps, 65 of 65 → 1.0.
    // (4 × 2.0 + 2 × 1.0) / 6 = 1.6667.
    $facts = [
        reconFact('|1', MatchState::Finished, '18:00', '19:00'),
        reconFact('|1', MatchState::Finished, '18:00', '19:10'),
        reconFact('|1', MatchState::Finished, '18:00', '19:30'),
        reconFact('|1', MatchState::Finished, '18:00', '19:50'),
        reconFact('|2', MatchState::Finished, '19:50', '20:40'),
        reconFact('|2', MatchState::Finished, '19:50', '20:55'),
        reconFact('|3', MatchState::Pending),
    ];

    expect(app(StageReconciler::class)->reconcile(reconEstimate(), $facts, new ProgressClock, reconAt('21:00'), true)->calibration)
        ->toEqualWithDelta(1.6667, 0.0001);

    // One round of 300 minutes against 55: 5.45, clamped to 2.5.
    $slow = [
        ...array_map(fn (int $i): MatchFact => reconFact('|1', MatchState::Finished, '18:00', '23:00'), range(1, 4)),
        reconFact('|2', MatchState::Pending),
        reconFact('|2', MatchState::Pending),
        reconFact('|3', MatchState::Pending),
    ];

    expect(app(StageReconciler::class)->reconcile(reconEstimate(), $slow, new ProgressClock, reconAt('23:00'), true)->calibration)
        ->toBe(2.5)
        ->and(app(StageReconciler::class)->reconcile(reconEstimate(), $slow, new ProgressClock, reconAt('23:00'), false)->calibration)
        ->toBe(1.0);
});

it('calls a stage done when every round is finished, and a leaderboard when it is closed', function (): void {
    $facts = [
        ...array_slice(reconRoundOneDone('19:00'), 0, 4),
        reconFact('|2', MatchState::Finished, '19:00', '20:00'),
        reconFact('|2', MatchState::Finished, '19:00', '20:10'),
        reconFact('|3', MatchState::Finished, '20:10', '21:00'),
    ];

    $done = app(StageReconciler::class)->reconcile(reconEstimate(), $facts, new ProgressClock, reconAt('21:30'), true);

    expect($done->done)->toBeTrue()
        ->and($done->projectedEndsAt->format('H:i'))->toBe('21:00')
        ->and($done->remainingReserveMinutes())->toBe(0);
});
