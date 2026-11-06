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
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Enums\StageEntrySource;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Removes a stage while it is undrawn (board design §9.3). The first stage
 * is the competition's own and goes with it; a drawn stage holds matches
 * people may already be playing.
 *
 * Only the **last** stage may go, not merely "a later one": removing a
 * stage in the middle would re-parent whatever comes after it onto an
 * `advance_count` written for the stage being removed (final review, part
 * 3, M3). Takes the competition lock first, the order every other writer
 * uses (`GuardsCompetitionLifecycle`), before locking the stage itself.
 */
final class RemoveStage implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use GuardsCompetitionLifecycle;
    use RecordsPlanning;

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

    public function handle(Stage $stage): void
    {
        DB::transaction(function () use ($stage): void {
            $competition = $this->lockedCompetition($stage->competition_id);

            $locked = Stage::withoutBrandScope()->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            $isFirst = ! Stage::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('competition_id', $locked->competition_id)
                ->where('sequence', '<', $locked->sequence)
                ->exists();

            $isLast = ! Stage::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('competition_id', $locked->competition_id)
                ->where('sequence', '>', $locked->sequence)
                ->exists();

            if ($isFirst || ! $isLast || $locked->isGenerated()) {
                throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] cannot be removed: only an undrawn last stage behind the first one can.',
                    $locked->id,
                ));
            }

            // `advance_count` on the stage before means "how many the next
            // stage takes from this one" (`AddStage`). When the stage going
            // was that next stage, nothing reads the number any more, and
            // a `signup`-source stage added later would inherit it into the
            // board's field estimate (`StageInputsLoader`, #679). A stage
            // that took its field from signup read nothing of it.
            if ($locked->entry_source === StageEntrySource::PreviousStage) {
                Stage::withoutBrandScope()
                    ->where('brand_id', $locked->brand_id)
                    ->where('competition_id', $locked->competition_id)
                    ->where('sequence', '<', $locked->sequence)
                    ->orderByDesc('sequence')
                    ->first()
                    ?->forceFill(['advance_count' => null])
                    ->save();
            }

            StagePlan::withoutBrandScope()->where('stage_id', $locked->id)->delete();

            $locked->delete();

            $this->recordPlanning('competition.stage-removed', (string) $locked->getKey(), $locked->brand_id, ['competition_id' => $locked->competition_id, 'name' => $locked->name]);

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });
        });
    }
}
