<?php

declare(strict_types=1);

namespace Konventix\Competition\Board;

use Carbon\CarbonImmutable;
use Konventix\Competition\Board\Estimation\ProgressClock;
use Konventix\Competition\Board\Estimation\StageEstimator;
use Konventix\Competition\Board\Loading\PauseClockLoader;
use Konventix\Competition\Board\Loading\StageInputs;
use Konventix\Competition\Board\Loading\StageInputsLoader;
use Konventix\Competition\Board\Reconciliation\CalibrationEvidence;
use Konventix\Competition\Board\Reconciliation\StageReconciler;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;
use Konventix\Competition\Models\EventSummary;

/**
 * One competition, stage after stage (board design §5.1, §5.2): the first
 * stage anchors at the competition's `starts_at` (else the event's start,
 * else now), every later one at the previous stage's projected end unless
 * its plan fixes a start. `project()` is pure; `for()` loads.
 */
final class CompetitionTimeline
{
    public function __construct(
        private readonly StageEstimator $estimator,
        private readonly StageReconciler $reconciler,
        private readonly StageInputsLoader $loader,
        private readonly PauseClockLoader $pauses,
    ) {}

    /**
     * @param  list<StageInputs>  $stages
     */
    public function project(
        Competition $competition,
        array $stages,
        int $minutesPerMap,
        ProgressClock $clock,
        CarbonImmutable $now,
        ?CarbonImmutable $fallbackAnchor = null,
    ): TimelineResult {
        // Neither the competition nor the event supplies a start: the
        // anchor below is `$now` itself, which moves every time this runs
        // (final review, I3) — the caller must not announce that as if it
        // were a real end.
        $anchoredAtNow = $competition->starts_at === null && $fallbackAnchor === null;

        $anchor = $competition->starts_at === null
            ? ($fallbackAnchor ?? $now)
            : CarbonImmutable::instance($competition->starts_at);

        $projections = [];
        // The competition's calibration evidence, accumulated stage by
        // stage (final review, I4): each stage inherits the sums from every
        // stage before it and hands the combined total to the next one.
        $evidence = CalibrationEvidence::none();

        foreach ($stages as $input) {
            $estimate = $this->estimator->estimate(
                stageId: $input->stage->id,
                format: $input->format,
                shapes: $input->shapes,
                bestOf: $input->bestOf,
                minutesPerMap: $minutesPerMap,
                plan: $input->plan,
                anchor: $anchor,
                clock: $clock,
                entrantCount: $input->entrantCount,
            );

            $projection = $this->reconciler->reconcile(
                $estimate,
                $input->facts,
                $clock,
                $now,
                $input->plan->calibrate,
                $input->stage->closed_at === null ? null : CarbonImmutable::instance($input->stage->closed_at),
                $evidence,
            );

            $projections[] = $projection;
            $anchor = $projection->projectedEndsAt;
            $evidence = $projection->evidence;
        }

        $last = $projections === [] ? null : $projections[array_key_last($projections)];

        return new TimelineResult($projections, $last?->estimate->plannedEndsAt, $last?->projectedEndsAt, $anchoredAtNow);
    }

    public function for(Competition $competition, ?CarbonImmutable $now = null): TimelineResult
    {
        $summary = EventSummary::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('event_id', $competition->event_id)
            ->first();

        return $this->project(
            $competition,
            $this->loader->forCompetitions([$competition])[(string) $competition->getKey()] ?? [],
            (int) (Discipline::withoutBrandScope()->whereKey($competition->discipline_id)->value('avg_match_minutes') ?? 30),
            $this->pauses->forEvent($competition->brand_id, $competition->event_id),
            $now ?? CarbonImmutable::now(),
            $summary?->startsAtInstant(),
        );
    }
}
