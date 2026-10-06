<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\Estimation\RoundShapeReader;
use Konventix\Competition\Board\Estimation\StageEstimate;
use Konventix\Competition\Board\Estimation\StageEstimator;
use Konventix\Competition\Board\Estimation\StagePlanInput;
use Konventix\Competition\Board\Estimation\TurnaroundDefaults;
use Konventix\Competition\Board\Metrics\Blocking;
use Konventix\Competition\Board\Metrics\Dispersion;
use Konventix\Competition\Board\Metrics\Phases;
use Konventix\Competition\Board\Metrics\Slack;
use Konventix\Competition\Board\Metrics\StageStatusResolver;
use Konventix\Competition\Board\Metrics\WorkDone;
use Konventix\Competition\Board\Reconciliation\MatchFact;
use Konventix\Competition\Board\Reconciliation\StageReconciler;
use Konventix\Competition\Enums\BlockStatus;
use Konventix\Competition\Enums\MatchState;
use Konventix\Competition\Enums\SlackState;
use Konventix\Competition\Enums\StageFormat;

function metricsAt(string $time): CarbonImmutable
{
    return CarbonImmutable::parse('2026-11-20 '.$time, 'UTC');
}

function metricsEstimate(StageFormat $format, int $entrants, int $bestOf = 1): StageEstimate
{
    $flat = TurnaroundDefaults::flatFor($format);

    return app(StageEstimator::class)->estimate(
        'stage', $format, app(RoundShapeReader::class)->planned($format, ['best_of' => $bestOf], $entrants),
        $bestOf, 30, new StagePlanInput($flat['turnaround'], $flat['reserve']), metricsAt('18:00'), new ProgressClock, $entrants,
    );
}

function metricsFact(string $key, MatchState $state, int $score = 0, bool $bye = false, ?string $scheduled = null, ?string $finished = null, array $sides = []): MatchFact
{
    static $n = 0;

    return new MatchFact('mf'.(++$n), $key, $state, $bye, null, $scheduled === null ? null : metricsAt($scheduled),
        $finished === null ? null : metricsAt($finished), $score, $sides);
}

it('reads the upper half of a group stage finished and the lower half untouched as 50% work and dispersion 1', function (): void {
    // Group stage of 8: two groups of four, three rounds of two matches per
    // group → 12 matches, 12 maps. Group A (6 matches) done 1:0, group B open.
    $estimate = metricsEstimate(StageFormat::GroupStage, 8);
    $facts = [];

    foreach ([1, 2, 3] as $round) {
        $facts[] = metricsFact("group|{$round}", MatchState::Finished, 1);
        $facts[] = metricsFact("group|{$round}", MatchState::Finished, 1);
        $facts[] = metricsFact("group|{$round}", MatchState::Pending);
        $facts[] = metricsFact("group|{$round}", MatchState::Pending);
    }

    expect(WorkDone::of($estimate, $facts))->toBe(['played' => 6.0, 'expected' => 12.0, 'share' => 0.5])
        ->and(Dispersion::of($estimate, $facts))->toBe(['value' => 1.0, 'left' => 'group|1', 'right' => 'group|3']);
});

it('counts a Bo3 won 2:1 as three maps, a live match as half, byes as nothing', function (): void {
    $estimate = metricsEstimate(StageFormat::SingleElimination, 4, 3);

    expect(WorkDone::of($estimate, [metricsFact('|1', MatchState::Finished, 3)])['played'])->toBe(3.0)
        ->and(WorkDone::of($estimate, [metricsFact('|1', MatchState::Live)])['played'])->toBe(1.25)
        ->and(WorkDone::of($estimate, [metricsFact('|1', MatchState::Finished, 1, true)])['played'])->toBe(0.0)
        // A forfeit recorded 0:0 still counts one map.
        ->and(WorkDone::of($estimate, [metricsFact('|1', MatchState::Finished, 0)])['played'])->toBe(1.0);
});

it('has no dispersion while nothing is finished or nothing is open', function (): void {
    $estimate = metricsEstimate(StageFormat::SingleElimination, 4);

    expect(Dispersion::of($estimate, [metricsFact('|1', MatchState::Pending)])['value'])->toBe(0.0)
        ->and(Dispersion::of($estimate, [])['value'])->toBe(0.0);
});

it('calls a block stalled after one and a half turnarounds without a result, unless a pause is on', function (): void {
    // SE 4: round 1 (distance 1) turnaround 65 → stalled after 97.5 minutes.
    $estimate = metricsEstimate(StageFormat::SingleElimination, 4);
    $facts = [
        metricsFact('|1', MatchState::Scheduled, scheduled: '18:00', sides: ['a', 'b']),
        metricsFact('|1', MatchState::Scheduled, scheduled: '18:00', sides: ['c', 'd']),
        metricsFact('|2', MatchState::Pending),
    ];

    $at = fn (string $now): BlockStatus => StageStatusResolver::of(
        app(StageReconciler::class)->reconcile($estimate, $facts, new ProgressClock, metricsAt($now), true),
        $facts,
        false,
        metricsAt($now),
    );

    expect($at('19:37'))->toBe(BlockStatus::Running)
        ->and($at('19:38'))->toBe(BlockStatus::Stalled)
        ->and(StageStatusResolver::of(
            app(StageReconciler::class)->reconcile($estimate, $facts, new ProgressClock, metricsAt('19:38'), true),
            $facts, true, metricsAt('19:38'),
        ))->toBe(BlockStatus::Running)
        ->and(StageStatusResolver::of(
            app(StageReconciler::class)->reconcile($estimate, [], new ProgressClock, metricsAt('12:00'), true),
            [], false, metricsAt('12:00'),
        ))->toBe(BlockStatus::NotStarted);
});

it('puts slack into its four states at their thresholds', function (): void {
    $deadline = CarbonImmutable::parse('2026-11-22 10:00', 'UTC');
    $state = fn (string $end, int $reserves): array => Slack::of($deadline, CarbonImmutable::parse($end, 'UTC'), $reserves);

    // Reserves 50: ahead from 110 minutes, on track from 50, behind from 0.
    expect($state('2026-11-22 08:10', 50))->toBe(['minutes' => 110, 'state' => SlackState::Ahead])
        ->and($state('2026-11-22 08:11', 50))->toBe(['minutes' => 109, 'state' => SlackState::OnTrack])
        ->and($state('2026-11-22 09:10', 50))->toBe(['minutes' => 50, 'state' => SlackState::OnTrack])
        ->and($state('2026-11-22 09:11', 50))->toBe(['minutes' => 49, 'state' => SlackState::Behind])
        ->and($state('2026-11-22 10:00', 50))->toBe(['minutes' => 0, 'state' => SlackState::Behind])
        ->and($state('2026-11-22 10:00:30', 50))->toBe(['minutes' => -1, 'state' => SlackState::Critical]);
});

it('draws the signup, closed and check-in phases', function (): void {
    $phases = Phases::of(metricsAt('08:00'), metricsAt('17:00'), metricsAt('18:00'), metricsAt('18:00'), 30, true);

    expect(array_map(fn (array $p): array => [$p['kind'], $p['startsAt']->format('H:i'), $p['endsAt']->format('H:i')], $phases))->toBe([
        ['signup_open', '08:00', '17:00'],
        ['signup_closed', '17:00', '18:00'],
        ['check_in', '17:30', '18:00'],
    ])
        ->and(Phases::of(null, null, null, null, 30, false))->toBe([]);
});

it('blocks a match on a person live or due elsewhere, counting a person once per match', function (): void {
    $busy = Blocking::busyIn([
        ['competitionId' => 'other', 'userIds' => ['u1'], 'live' => true, 'due' => false],
        ['competitionId' => 'other', 'userIds' => ['u5'], 'live' => false, 'due' => true],
        ['competitionId' => 'here', 'userIds' => ['u3'], 'live' => true, 'due' => false],
        ['competitionId' => 'other', 'userIds' => ['u9'], 'live' => false, 'due' => false],
    ]);

    expect($busy)->toBe(['u1' => ['other'], 'u5' => ['other'], 'u3' => ['here']])
        ->and(Blocking::of('here', [['u1', 'u2'], ['u3', 'u4'], ['u5', 'u6', 'u5'], ['u9', 'u8']], [['u1'], ['u2'], ['u5', 'u5']], $busy))
        ->toBe(['share' => 0.5, 'entrantsElsewhere' => 2]);
});

it('blocks a match whose game-server session failed or went unhealthy, besides people busy elsewhere (#423)', function (): void {
    expect(Blocking::sessionFailed('unhealthy'))->toBeTrue()
        ->and(Blocking::sessionFailed('server_lost'))->toBeTrue()
        ->and(Blocking::sessionFailed('missing_game_accounts'))->toBeTrue()
        ->and(Blocking::sessionFailed('live'))->toBeFalse()
        ->and(Blocking::sessionFailed(null))->toBeFalse();

    // Four open matches: u1 is busy elsewhere, the third one's server is lost,
    // the fourth is both. Without the flags only two are blocked.
    $busy = ['u1' => ['other']];
    $rosters = [['u1', 'u2'], ['u3', 'u4'], ['u5', 'u6'], ['u1', 'u7']];

    expect(Blocking::of('here', $rosters, [], $busy))->toBe(['share' => 0.5, 'entrantsElsewhere' => 0])
        ->and(Blocking::of('here', $rosters, [], $busy, [false, false, true, true]))->toBe(['share' => 0.75, 'entrantsElsewhere' => 0]);
});

it('carries a session state on the fact, null by default', function (): void {
    expect(metricsFact('single|1', MatchState::Scheduled)->sessionState)->toBeNull()
        ->and((new MatchFact('m', 'single|1', MatchState::Scheduled, false, null, null, null, 0, [], 'handler_lost'))->sessionState)->toBe('handler_lost');
});
