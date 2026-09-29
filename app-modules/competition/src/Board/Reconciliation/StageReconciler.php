<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Reconciliation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\Estimation\RoundEstimate;
use Konventix\Competition\Board\Estimation\StageEstimate;
use Konventix\Competition\Enums\MatchState;

/**
 * Reconciles a stage's estimate with its matches (board design §5.2):
 *
 * - a **finished wave** takes its actual span, from the earliest start
 *   (else scheduled time, else the previous wave's end) to the latest
 *   finish;
 * - the **current wave** (the first with an open match) ends at the later
 *   of its planned span from its start and `now + remaining share ×
 *   turnaround`, never before now while a match is open;
 * - **later waves** follow from there, laid through the pauses;
 * - an **undrawn stage with no facts** (and not a closed leaderboard) is
 *   laid from `max(anchor, now)` through the clock instead of keeping a
 *   past anchor (final review, I1): only the live projection moves, since
 *   before the event the anchor is already in the future;
 * - **calibration**: the map-weighted ratio of actual to planned turnaround
 *   over the finished waves, clamped to [0.5, 2.5], scales everything not
 *   yet finished, *and* an unstarted stage's re-lay; the sums are inherited
 *   from the stages before it in the same competition (spec §5.2, "per
 *   competition"; final review, I4) — `$inherited` carries them in, the
 *   projection's own `evidence` carries the running total back out for the
 *   next stage; `calibrate: false` pins the factor this stage applies to 1,
 *   but its own finished waves still count toward what later stages inherit.
 *
 * A stage without facts keeps its estimate. The plan is never rewritten.
 * Pure.
 */
final class StageReconciler
{
    public const float CALIBRATION_MIN = 0.5;

    public const float CALIBRATION_MAX = 2.5;

    /**
     * @param  list<MatchFact>  $facts
     */
    public function reconcile(
        StageEstimate $estimate,
        array $facts,
        ProgressClock $clock,
        CarbonImmutable $now,
        bool $calibrate,
        ?CarbonImmutable $leaderboardClosedAt = null,
        CalibrationEvidence $inherited = new CalibrationEvidence(0.0, 0.0),
    ): StageProjection {
        if ($estimate->isLeaderboard) {
            return $this->leaderboard($estimate, $now, $leaderboardClosedAt, $inherited);
        }

        $byKey = [];

        foreach ($facts as $fact) {
            if (! $fact->isBye) {
                $byKey[$fact->roundKey][] = $fact;
            }
        }

        $waves = $estimate->waves();

        if ($byKey === [] || $waves === []) {
            return $this->asPlanned($estimate, $clock, $now, $calibrate, $inherited);
        }

        $finished = $this->finishedWaves($waves, $byKey, $estimate->plannedStartsAt);
        $evidence = $inherited->plus($this->evidenceOf($waves, $finished, $clock));
        $factor = $calibrate ? $evidence->factor(self::CALIBRATION_MIN, self::CALIBRATION_MAX) : 1.0;

        $rounds = [];
        $cursor = $estimate->plannedStartsAt;
        $currentFound = false;
        $playableSince = null;
        $lastResultAt = null;

        foreach ($waves as $wave => $waveRounds) {
            $waveFacts = $this->factsOf($waveRounds, $byKey);

            if (isset($finished[$wave])) {
                [$start, $end] = $finished[$wave];

                foreach ($waveRounds as $round) {
                    $rounds[] = new ProjectedRound($round, $start, $end, $start, $end, true, false);
                }

                $cursor = $end;

                continue;
            }

            $span = count($waveRounds) > 0 ? max(array_map(static fn (RoundEstimate $round): int => $round->span(), $waveRounds)) : 0;

            if (! $currentFound) {
                $currentFound = true;
                $actualStart = $this->earliestStart($waveFacts, $now);
                $start = $actualStart ?? ($finished === [] ? $clock->startAt($estimate->plannedStartsAt) : $clock->startAt($cursor));
                $turnaround = count($waveRounds) > 0 ? max(array_map(static fn (RoundEstimate $round): int => $round->turnaround, $waveRounds)) : 0;

                $shifted = $clock->advance($start, $span * $factor);
                $live = $clock->advance($now, $this->remainingShare($waveRounds, $waveFacts) * $turnaround * $factor);
                $end = $shifted > $live ? $shifted : $live;

                if ($waveFacts !== [] && $this->anyOpen($waveFacts) && $end < $now) {
                    $end = $now;
                }

                $playableSince = $start;
                $lastResultAt = $this->latestFinish($waveFacts);

                foreach ($waveRounds as $round) {
                    $rounds[] = new ProjectedRound($round, $start, $end, $actualStart, null, false, true);
                }

                $cursor = $end;

                continue;
            }

            $start = $clock->startAt($cursor);
            $end = $clock->advance($start, $span * $factor);

            foreach ($waveRounds as $round) {
                $rounds[] = new ProjectedRound($round, $start, $end, null, null, false, false);
            }

            $cursor = $end;
        }

        return new StageProjection(
            estimate: $estimate,
            rounds: $rounds,
            projectedStartsAt: $rounds[0]->projectedStartsAt,
            projectedEndsAt: $cursor,
            calibration: $factor,
            lastResultAt: $lastResultAt,
            playableSince: $playableSince,
            done: count($finished) === count($waves),
            evidence: $evidence,
        );
    }

    private function leaderboard(StageEstimate $estimate, CarbonImmutable $now, ?CarbonImmutable $closedAt, CalibrationEvidence $inherited): StageProjection
    {
        $end = $closedAt
            ?? ($now > $estimate->plannedStartsAt && $now > $estimate->plannedEndsAt ? $now : $estimate->plannedEndsAt);

        return new StageProjection($estimate, [], $estimate->plannedStartsAt, $end, 1.0, null, null, $closedAt !== null, $inherited);
    }

    /**
     * A stage with no facts to reconcile against (undrawn, or every match
     * still a bye): live from `max(plannedStartsAt, now)` through the clock,
     * scaled by the factor inherited from the competition's earlier stages
     * (final review, I1 + I4). Before the event `now` is behind the anchor
     * and nothing moves; only once the event is running can an idle stage
     * be caught up to the present.
     */
    private function asPlanned(StageEstimate $estimate, ProgressClock $clock, CarbonImmutable $now, bool $calibrate, CalibrationEvidence $inherited): StageProjection
    {
        $factor = $calibrate ? $inherited->factor(self::CALIBRATION_MIN, self::CALIBRATION_MAX) : 1.0;
        $start = $clock->startAt($now > $estimate->plannedStartsAt ? $now : $estimate->plannedStartsAt);

        $rounds = [];
        $cursor = $start;

        foreach ($estimate->waves() as $waveRounds) {
            $span = count($waveRounds) > 0 ? max(array_map(static fn (RoundEstimate $round): int => $round->span(), $waveRounds)) : 0;
            $waveStart = $clock->startAt($cursor);
            $waveEnd = $clock->advance($waveStart, $span * $factor);

            foreach ($waveRounds as $round) {
                $rounds[] = new ProjectedRound($round, $waveStart, $waveEnd, null, null, false, false);
            }

            $cursor = $waveEnd;
        }

        return new StageProjection($estimate, $rounds, $start, $cursor, $factor, null, null, false, $inherited);
    }

    /**
     * The leading waves whose every match is settled, with their actual span.
     *
     * @param  array<int, list<RoundEstimate>>  $waves
     * @param  array<string, list<MatchFact>>  $byKey
     * @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>
     */
    private function finishedWaves(array $waves, array $byKey, CarbonImmutable $cursor): array
    {
        $finished = [];

        foreach ($waves as $wave => $waveRounds) {
            $waveFacts = $this->factsOf($waveRounds, $byKey);

            if ($waveFacts === [] || $this->anyOpen($waveFacts)) {
                break;
            }

            $start = $this->earliestStart($waveFacts, null) ?? $cursor;
            $end = $this->latestFinish($waveFacts) ?? $start;
            $finished[$wave] = [$start, $end];
            $cursor = $end;
        }

        return $finished;
    }

    /**
     * This stage's own contribution to the competition's calibration
     * evidence (final review, I4): the map-weighted sum of actual over
     * planned turnaround across its own finished waves, unclamped — clamping
     * happens once, after a later stage's evidence is inherited and added.
     *
     * @param  array<int, list<RoundEstimate>>  $waves
     * @param  array<int, array{0: CarbonImmutable, 1: CarbonImmutable}>  $finished
     */
    private function evidenceOf(array $waves, array $finished, ProgressClock $clock): CalibrationEvidence
    {
        $weighted = 0.0;
        $weights = 0.0;

        foreach ($finished as $wave => [$start, $end]) {
            $waveRounds = $waves[$wave];
            $planned = count($waveRounds) > 0 ? max(array_map(static fn (RoundEstimate $round): int => $round->turnaround, $waveRounds)) : 0;
            $weight = array_sum(array_map(static fn (RoundEstimate $round): float => $round->mapsExpected(), $waveRounds));

            if ($planned <= 0 || $weight <= 0.0) {
                continue;
            }

            $weighted += $weight * ($clock->progressBetween($start, $end) / $planned);
            $weights += $weight;
        }

        return new CalibrationEvidence($weighted, $weights);
    }

    /**
     * @param  list<RoundEstimate>  $waveRounds
     * @param  list<MatchFact>  $waveFacts
     */
    private function remainingShare(array $waveRounds, array $waveFacts): float
    {
        $expected = array_sum(array_map(static fn (RoundEstimate $round): float => $round->mapsExpected(), $waveRounds));

        if ($expected <= 0.0) {
            return 0.0;
        }

        $perMatch = $waveRounds[0]->expectedMaps;
        $done = 0.0;

        foreach ($waveFacts as $fact) {
            $done += match (true) {
                $fact->isSettled() => $perMatch,
                $fact->state === MatchState::Live => $perMatch / 2,
                default => 0.0,
            };
        }

        return max(0.0, min(1.0, 1 - $done / $expected));
    }

    /**
     * @param  list<RoundEstimate>  $waveRounds
     * @param  array<string, list<MatchFact>>  $byKey
     * @return list<MatchFact>
     */
    private function factsOf(array $waveRounds, array $byKey): array
    {
        $facts = [];

        foreach ($waveRounds as $round) {
            array_push($facts, ...($byKey[$round->shape->key] ?? []));
        }

        return $facts;
    }

    /**
     * @param  list<MatchFact>  $facts
     */
    private function anyOpen(array $facts): bool
    {
        foreach ($facts as $fact) {
            if ($fact->isOpen()) {
                return true;
            }
        }

        return false;
    }

    /**
     * The earliest start (else scheduled time) of a wave's matches; with
     * `$notAfter`, only moments that have already happened count.
     *
     * @param  list<MatchFact>  $facts
     */
    private function earliestStart(array $facts, ?CarbonImmutable $notAfter): ?CarbonImmutable
    {
        $earliest = null;

        foreach ($facts as $fact) {
            $moment = $fact->startedAt ?? $fact->scheduledAt;

            if ($moment === null || ($notAfter !== null && $moment > $notAfter)) {
                continue;
            }

            if ($earliest === null || $moment < $earliest) {
                $earliest = $moment;
            }
        }

        return $earliest;
    }

    /**
     * @param  list<MatchFact>  $facts
     */
    private function latestFinish(array $facts): ?CarbonImmutable
    {
        $latest = null;

        foreach ($facts as $fact) {
            if ($fact->finishedAt !== null && ($latest === null || $fact->finishedAt > $latest)) {
                $latest = $fact->finishedAt;
            }
        }

        return $latest;
    }
}
