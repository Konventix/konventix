<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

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
        $hasShifts = Shift::withoutBrandScope()
            ->where('brand_id', $team->brand_id)
            ->where('team_id', $team->id)
            ->exists();

        if ($hasShifts) {
            throw TeamHasShifts::for($team->id);
        }

        $team->delete();
    }
}
