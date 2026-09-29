<?php

declare(strict_types=1);

namespace Konventix\Competition\Board\Estimation;

use Carbon\CarbonImmutable;
use Konventix\Competition\Enums\StageFormat;

/**
 * The estimate per stage (board design §5.1): per round, expected maps from
 * `best_of`, play minutes from the discipline's minutes per map, turnaround
 * and reserve from the round's override, else the block's numbers once the
 * organizer changed them, else the per-position defaults (ruling 5) —
 * turnaround floored at the play time. Rounds of one wave run side by side
 * (ruling 4); waves run end to end from the anchor, laid through the pauses
 * by the `ProgressClock`. A leaderboard has no rounds and lasts its
 * `leaderboard_minutes`.
 *
 * Pure: everything it needs is an argument.
 */
final class StageEstimator
{
    /**
     * @param  list<RoundShape>  $shapes
     */
    public function estimate(
        string $stageId,
        StageFormat $format,
        array $shapes,
        int $bestOf,
        int $minutesPerMap,
        StagePlanInput $plan,
        CarbonImmutable $anchor,
        ProgressClock $clock,
        int $entrantCount,
    ): StageEstimate {
        $start = $clock->startAt($plan->plannedStartsAt ?? $anchor);

        if ($format === StageFormat::Leaderboard) {
            return new StageEstimate(
                stageId: $stageId,
                rounds: [],
                plannedStartsAt: $start,
                plannedEndsAt: $clock->advance($start, $plan->leaderboardMinutes ?? TurnaroundDefaults::LEADERBOARD_MINUTES),
                isLeaderboard: true,
                entrantCount: $entrantCount,
            );
        }

        $maps = ExpectedMaps::forBestOf($bestOf);
        $play = (int) ceil($maps * max(1, $minutesPerMap));
        $flat = TurnaroundDefaults::flatFor($format);
        $blockEdited = $plan->turnaroundMinutes !== $flat['turnaround'] || $plan->reserveMinutes !== $flat['reserve'];

        $byWave = [];

        foreach ($shapes as $shape) {
            $byWave[$shape->wave][] = $shape;
        }

        ksort($byWave);

        $rounds = [];
        $cursor = $start;

        foreach ($byWave as $waveShapes) {
            $waveStart = $clock->startAt($cursor);
            $sized = [];

            foreach ($waveShapes as $shape) {
                $override = $plan->roundOverrides[$shape->key] ?? [];
                $default = $blockEdited
                    ? ['turnaround' => $plan->turnaroundMinutes, 'reserve' => $plan->reserveMinutes]
                    : TurnaroundDefaults::forPosition($format, $shape->distanceFromFinal);

                $sized[] = [
                    'shape' => $shape,
                    'turnaround' => max($play, (int) ($override['turnaround'] ?? $default['turnaround'])),
                    'reserve' => max(0, (int) ($override['reserve'] ?? $default['reserve'])),
                    'overridden' => $override !== [],
                ];
            }

            $span = max(array_map(static fn (array $round): int => $round['turnaround'] + $round['reserve'], $sized));
            $waveEnd = $clock->advance($waveStart, $span);

            foreach ($sized as $round) {
                $rounds[] = new RoundEstimate(
                    shape: $round['shape'],
                    expectedMaps: $maps,
                    playMinutes: $play,
                    turnaround: $round['turnaround'],
                    reserve: $round['reserve'],
                    overridden: $round['overridden'],
                    plannedStartsAt: $waveStart,
                    plannedEndsAt: $waveEnd,
                );
            }

            $cursor = $waveEnd;
        }

        return new StageEstimate(
            stageId: $stageId,
            rounds: $rounds,
            plannedStartsAt: $start,
            plannedEndsAt: $cursor,
            isLeaderboard: false,
            entrantCount: $entrantCount,
        );
    }
}
