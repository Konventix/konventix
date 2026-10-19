<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Actions\Concerns\GuardsCompetitionLifecycle;
use Konventix\Competition\Board\AnnounceProjectedEnd;
use Konventix\Competition\Board\Events\BoardInputChanged;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;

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
final class RemoveStage
{
    use GuardsCompetitionLifecycle;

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

            StagePlan::withoutBrandScope()->where('stage_id', $locked->id)->delete();

            $locked->delete();

            DB::afterCommit(static function () use ($competition): void {
                event(new BoardInputChanged($competition->brand_id, $competition->event_id));
                app(AnnounceProjectedEnd::class)->handle($competition);
            });
        });
    }
}
