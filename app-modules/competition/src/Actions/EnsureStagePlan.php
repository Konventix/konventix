<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Konventix\Competition\Board\Estimation\TurnaroundDefaults;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;

/**
 * Gives a stage its plan row (board design §4.1): "a plan row is created
 * with its stage … so the board never meets a stage without one". Called
 * wherever a stage is created, and by `competition:board-backfill-plans`
 * for stages older than the table. A second call returns the existing row.
 *
 * `defaultsFor()` is also what the board reads for a stage whose row is
 * missing, so a read never has to write.
 */
final class EnsureStagePlan
{
    /**
     * @return array<string, mixed>
     */
    public static function defaultsFor(Stage $stage): array
    {
        $flat = TurnaroundDefaults::flatFor($stage->stageFormat() ?? StageFormat::SingleElimination);

        return [
            'stage_id' => $stage->id,
            'planned_starts_at' => null,
            'turnaround_minutes' => $flat['turnaround'],
            'reserve_minutes' => $flat['reserve'],
            'entrant_count_override' => null,
            'leaderboard_minutes' => $stage->isLeaderboard() ? TurnaroundDefaults::LEADERBOARD_MINUTES : null,
            'calibrate' => true,
            'round_overrides' => [],
            'notes' => null,
        ];
    }

    public function handle(Stage $stage): StagePlan
    {
        /** @var StagePlan|null $existing */
        $existing = StagePlan::withoutBrandScope()->where('stage_id', $stage->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $plan = new StagePlan(self::defaultsFor($stage));
        $plan->forceFill(['brand_id' => $stage->brand_id])->save();

        return $plan;
    }
}
