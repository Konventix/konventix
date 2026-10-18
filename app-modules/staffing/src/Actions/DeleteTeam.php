<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\Team;

/**
 * Deletes an empty team. A team with shifts — drafts included — is refused:
 * the lead moves or deletes them first.
 */
final class DeleteTeam implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageTeams;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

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
