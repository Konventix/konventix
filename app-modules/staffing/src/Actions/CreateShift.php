<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Actions\Concerns\ResolvesShiftWindow;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;

/**
 * Creates a draft shift with its roles. Drafts are invisible to volunteers
 * until `PublishShift`; the brand comes from the team (ADR-0010).
 *
 * Capability `manage-shifts`; a shift created **with roles** also needs
 * `manage-shift-roles` (spec §5, addendum §5), checked in `authorize()` so a
 * planner without it creates a shift with no roles. The `staffing.shift-created`
 * audit entry follows the commit. The roles are told apart
 * by the `ShiftInput` among the arguments; a check without one (the roster
 * page's "may create shifts" flag) asks the first half only.
 */
final class CreateShift implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;
    use ResolvesShiftWindow;

    public static function capability(): BackedEnum
    {
        return Permission::ManageShifts;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if (! $this->mayActOnRows($actor, ...$arguments)) {
            return false;
        }

        foreach ($arguments as $argument) {
            if ($argument instanceof ShiftInput && $argument->roles !== [] && ! $actor->can(Permission::ManageShiftRoles)) {
                return false;
            }
        }

        return true;
    }

    public function handle(EventSummary $event, Team $team, ShiftInput $input): Shift
    {
        if ($team->event_id !== $event->event_id || $team->brand_id !== $event->brand_id) {
            throw new InvalidArgumentException(sprintf('Team [%s] does not belong to event [%s].', $team->id, $event->event_id));
        }

        [$start, $end] = $this->window($event, $input);

        return DB::transaction(function () use ($event, $team, $input, $start, $end): Shift {
            // Shared lock on the team: `DeleteTeam` takes it exclusively, so a
            // team cannot be deleted under a shift being created on it.
            Team::withoutBrandScope()->where('brand_id', $team->brand_id)->sharedLock()->findOrFail($team->id);

            $shift = new Shift([
                'team_id' => $team->id,
                'event_id' => $event->event_id,
                'title' => $input->title,
                'starts_at' => $start,
                'ends_at' => $end,
            ]);
            $shift->forceFill(['brand_id' => $team->brand_id])->save();

            foreach ($input->roles as $role) {
                $row = new ShiftRole([
                    'shift_id' => $shift->id,
                    'name' => $role->name,
                    'admission_role' => $role->admissionRole,
                    'required_headcount' => $role->requiredHeadcount,
                ]);
                $row->forceFill(['brand_id' => $team->brand_id])->save();
            }

            $this->announce(new RosterActionRecorded(
                action: 'staffing.shift-created',
                subjectId: $shift->id,
                brandId: $shift->brand_id,
                actorUserId: null,
                context: ['team_id' => $team->id, 'event_id' => $event->event_id, 'roles' => count($input->roles)],
            ));

            return $shift->refresh();
        });
    }
}
