<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\StagePlanData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Writes a stage's plan (board design §4.1, §7.3, §7.4): the Plan tab's
 * form and both drags on the board. `ManageSchedule`. Refused once the
 * competition is over. The plan is never written by the engine; only the
 * projection moves (§5.2).
 */
final class UpdateStagePlan implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;
    use RecordsPlanning;

    public function __construct(
        private readonly EnsureStagePlan $ensure,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageSchedule;
    }

    /**
     * The console row rule (ADR-0015 step 4, §5.1): every row's brand inside
     * the console scope with Competition on (`ChecksConsoleBrand`); a system
     * actor passes.
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(Stage $stage, StagePlanData $data): StagePlan
    {
        return DB::transaction(function () use ($stage, $data): StagePlan {
            $this->guardStillBeingPlayed($stage->competition_id);

            $plan = $this->ensure->handle($stage);

            $plan->forceFill([
                'planned_starts_at' => $data->plannedStartsAtInstant(),
                'turnaround_minutes' => $data->turnaroundMinutes,
                'reserve_minutes' => $data->reserveMinutes,
                'entrant_count_override' => $data->entrantCountOverride,
                'leaderboard_minutes' => $data->leaderboardMinutes,
                'calibrate' => $data->calibrate,
                'round_overrides' => $data->normalisedOverrides(),
                'notes' => $data->notes,
            ])->save();

            /** @var Competition $competition */
            $competition = Competition::withoutBrandScope()->findOrFail($stage->competition_id);

            $this->recordPlanning('competition.stage-plan-saved', (string) $stage->getKey(), $stage->brand_id, ['competition_id' => $stage->competition_id]);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));

                /** @var Competition $refreshed */
                $refreshed = Competition::withoutBrandScope()->findOrFail($competition->getKey());
                app(AnnounceProjectedEnd::class)->handle($refreshed);
            });

            return $plan;
        });
    }
}
