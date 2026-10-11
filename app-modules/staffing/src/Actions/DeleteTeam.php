<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * Deletes an empty team. A team with shifts — drafts included — is refused:
 * the lead moves or deletes them first.
 */
final class DeleteTeam
{
    public function handle(Team $team): void
    {
        DB::transaction(static function () use ($team): void {
            // The team row is locked so a `CreateShift` (which takes it shared)
            // cannot slip a shift in between the check and the delete.
            $locked = Team::withoutBrandScope()
                ->where('brand_id', $team->brand_id)
                ->whereKey($team->id)
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return;
            }

            $hasShifts = Shift::withoutBrandScope()
                ->where('brand_id', $team->brand_id)
                ->where('team_id', $team->id)
                ->exists();

            if ($hasShifts) {
                throw TeamHasShifts::for($team->id);
            }

            $locked->delete();
        });
    }
}
