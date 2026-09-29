<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Competition\Exceptions\StageDrawRefusedException;
use Konventix\Competition\Models\Stage;
use Konventix\Competition\Models\StagePlan;

/**
 * Removes a later stage while it is undrawn (board design §9.3). The first
 * stage is the competition's own and goes with it; a drawn stage holds
 * matches people may already be playing.
 */
final class RemoveStage
{
    public function handle(Stage $stage): void
    {
        DB::transaction(function () use ($stage): void {
            $locked = Stage::withoutBrandScope()->whereKey($stage->id)->lockForUpdate()->firstOrFail();

            $isFirst = ! Stage::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('competition_id', $locked->competition_id)
                ->where('sequence', '<', $locked->sequence)
                ->exists();

            if ($isFirst || $locked->isGenerated()) {
                throw new StageDrawRefusedException(sprintf(
                    'Stage [%s] cannot be removed: only an undrawn stage behind the first one can.',
                    $locked->id,
                ));
            }

            StagePlan::withoutBrandScope()->where('stage_id', $locked->id)->delete();

            $locked->delete();
        });
    }
}
