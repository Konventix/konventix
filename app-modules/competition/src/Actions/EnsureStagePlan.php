<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Konventix\Competition\Board\Estimation\TurnaroundDefaults;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Gives a stage its plan row (board design §4.1): "a plan row is created
 * with its stage … so the board never meets a stage without one". Called
 * wherever a stage is created, and by `competition:board-backfill-plans`
 * for stages older than the table. A second call returns the existing row.
 *
 * `defaultsFor()` is also what the board reads for a stage whose row is
 * missing, so a read never has to write.
 *
 * An inner Action (ADR-0015 step 4, R22): its outer Actions call it with
 * `->handle()`; a listener or command dispatches it as a named system actor;
 * no person may dispatch it (`SystemOnly`).
 */
final class EnsureStagePlan implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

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

    /**
     * Whether nobody has touched the plan's durations since the stage got
     * its format: they still equal the defaults of the stage as it is now.
     * Asked before a format changes, so that only an unedited plan follows
     * the new format (`UpdateCompetition`, `UpdateStage`).
     */
    public static function isUnedited(Stage $stage, StagePlan $plan): bool
    {
        $defaults = self::defaultsFor($stage);

        return $plan->turnaround_minutes === $defaults['turnaround_minutes']
            && $plan->reserve_minutes === $defaults['reserve_minutes']
            && $plan->leaderboard_minutes === $defaults['leaderboard_minutes'];
    }

    /**
     * Puts the plan's durations back to the defaults of the stage as it is
     * now (its new format), leaving the start, notes and overrides alone.
     */
    public static function resetToDefaults(Stage $stage, StagePlan $plan): void
    {
        $defaults = self::defaultsFor($stage);

        $plan->forceFill([
            'turnaround_minutes' => $defaults['turnaround_minutes'],
            'reserve_minutes' => $defaults['reserve_minutes'],
            'leaderboard_minutes' => $defaults['leaderboard_minutes'],
        ])->save();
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
