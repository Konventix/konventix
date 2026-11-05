<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionIdentity;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Actions\Concerns\HandsOnAdvanceCount;
use Konventix\Competition\Actions\Concerns\RecordsPlanning;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\CompetitionLifecycleException;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Stage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Edits a **later** stage that has not started (#681): its name, format,
 * where its field comes from, how many advance into it and the format's own
 * settings, under the same refusals as `AddStage` (`StageData`, the Grand
 * Prix ruleset, a stage-before to read from).
 *
 * ## What "started" is
 *
 * `Stage::hasStarted()`: drawn (`generated_at`, which is also when its
 * matches exist), closed, or holding any match, score entry, standing or
 * call to play. The first stage is not edited here at all, it belongs to
 * the competition form (`UpdateCompetition`, "First stage"). The check runs
 * under the competition's row lock and on the stage read again `FOR UPDATE`,
 * the lock every draw takes (`GuardsCompetitionLifecycle`), so a draw that
 * lands while the form is open, or in the very moment of the save, wins and
 * the edit is refused.
 *
 * ## Who advances
 *
 * `advance_count` is written onto the stage **before** (`AddStage`): the cut
 * is applied when this stage is drawn (`PreviousStageField`), not when the
 * stage before finishes, so changing it for an undrawn stage corrupts
 * nothing, even behind a stage that has finished or is drawn. Moving to
 * `signup` clears the number on the stage before, as `RemoveStage` does
 * (#679). When a later stage reads from this one and this stage's Grand Prix
 * ruleset fixes its number (D-CMP-55), the number is recomputed down the
 * chain; leaving that ruleset for another format is refused while a later
 * stage reads from it, because the number the later stage asked for is gone.
 *
 * ## The plan
 *
 * A changed format gives the plan the new format's durations if nobody edited
 * them, as `UpdateCompetition` does for the first stage; an edited plan stays.
 *
 * Emits what `AddStage` emits: the board's ping and the projected end after
 * commit, and the audit entry `competition.stage-updated`.
 */
final class UpdateStage implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionIdentity;
    use GuardsCompetitionLifecycle;
    use HandsOnAdvanceCount;
    use RecordsPlanning;

    public function __construct(
        private readonly EnsureStagePlan $plans,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageCompetitions;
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

    public function handle(Stage $stage, StageData $data): Stage
    {
        return DB::transaction(function () use ($stage, $data): Stage {
            $competition = $this->lockedCompetition($stage->competition_id);

            if ($competition->status->isTerminal()) {
                throw CompetitionLifecycleException::over($competition->id, $competition->status);
            }

            /** @var Stage $locked */
            $locked = Stage::withoutBrandScope()->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            /** @var Stage|null $previous */
            $previous = Stage::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('competition_id', $locked->competition_id)
                ->where('sequence', '<', $locked->sequence)
                ->orderByDesc('sequence')
                ->lockForUpdate()
                ->first();

            if ($previous === null) {
                throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] is the first stage: it is edited with the competition, under "First stage".',
                    $locked->id,
                ));
            }

            if ($locked->hasStarted()) {
                throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] has started: it is drawn or has results, and can no longer be edited.',
                    $locked->id,
                ));
            }

            $this->guardGrandPrixSettings($data->format, $data->settings, 'settings');

            $laterStages = Stage::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('competition_id', $locked->competition_id)
                ->where('sequence', '>', $locked->sequence)
                ->orderBy('sequence')
                ->lockForUpdate()
                ->get();

            $oldSource = $locked->entry_source;
            $oldFormat = $locked->format;
            $plan = $this->plans->handle($locked);
            $planUnedited = $oldFormat !== $data->format && EnsureStagePlan::isUnedited($locked, $plan);
            $handedOnByRule = $this->advancesByRule($locked);

            $locked->forceFill([
                'name' => $data->name,
                'format' => $data->format,
                'entry_source' => $data->entrySource,
                'settings' => $data->settings,
            ]);

            if ($laterStages->first()?->entry_source === StageEntrySource::PreviousStage && $handedOnByRule && ! $this->advancesByRule($locked)) {
                throw ValidationException::withMessages([
                    'format' => __('The next stage takes its field from this one, by this stage\'s own rules. Change the next stage first.'),
                ]);
            }

            // The number lives on the stage before (`AddStage`).
            if ($data->entrySource === StageEntrySource::PreviousStage) {
                $previous->forceFill(['advance_count' => $this->advanceHandedOn($previous, $data->advanceCount)])->save();
            } elseif ($oldSource === StageEntrySource::PreviousStage) {
                $previous->forceFill(['advance_count' => null])->save();
            }

            $locked->save();

            // A stage whose own ruleset fixes the number it hands on follows
            // its field, which this edit may have changed, down the chain.
            $chain = [$locked, ...$laterStages->all()];

            for ($i = 0; $i < count($chain) - 1; $i++) {
                if ($chain[$i + 1]->entry_source === StageEntrySource::PreviousStage && $this->advancesByRule($chain[$i])) {
                    $chain[$i]->forceFill(['advance_count' => $this->advanceHandedOn($chain[$i], $chain[$i]->advance_count)])->save();
                }
            }

            if ($planUnedited) {
                EnsureStagePlan::resetToDefaults($locked, $plan);
            }

            $this->recordPlanning('competition.stage-updated', (string) $locked->getKey(), $locked->brand_id, ['competition_id' => $locked->competition_id, 'name' => $data->name, 'format' => $data->format]);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });

            return $locked;
        });
    }
}
