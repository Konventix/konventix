<?php

declare(strict_types=1);

namespace Konventix\Staffing\Actions;

use BackedEnum;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Staffing\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Staffing\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Staffing\Actions\Concerns\ResolvesShiftWindow;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Events\RosterActionRecorded;
use Konventix\Staffing\Events\ShiftChanged;
use Konventix\Staffing\Exceptions\RoleHasAssignments;
use Konventix\Staffing\Exceptions\RoleNameTaken;
use Konventix\Staffing\Exceptions\ShiftRoleGone;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;

/**
 * Edits a shift under an optimistic lock (design §4.6): the caller names the
 * version it edited, and a mismatch is refused rather than merged.
 *
 * Roles are synced to the submission, but never under the people on them: a
 * role cannot shrink below its filled headcount or disappear while held.
 *
 * A role id that is not a role of the shift is refused (`ShiftRoleGone`), not
 * re-created as a new role.
 *
 * A target team that is gone (deleted meanwhile) is refused with `TeamGone`.
 *
 * A cancelled shift is refused outright: no version bump, no role changes.
 *
 * The `staffing.shift-updated` audit entry follows every save. `ShiftChanged` fires only for a published, live shift whose time or team
 * moved — the edits the people on it need to hear about.
 *
 * Capability `manage-shifts`; a submission whose roles differ from the stored
 * ones also needs `manage-shift-roles` (spec §5, addendum §5). That check is
 * `authorize()`, which runs before `handle()` compares the version: a stale
 * save with changed roles and no capability is refused as forbidden, not as
 * a version conflict (addendum §8 #4).
 */
final class UpdateShift implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

        $shift = null;
        $input = null;

        foreach ($arguments as $argument) {
            $shift = $argument instanceof Shift ? $argument : $shift;
            $input = $argument instanceof ShiftInput ? $argument : $input;
        }

        if ($shift === null || $input === null) {
            return true;
        }

        return ! $this->rolesChanged($shift, $input) || $actor->can(Permission::ManageShiftRoles);
    }

    /**
     * Whether the submitted roles differ from the stored ones, compared as
     * sorted `[id, name, admissionRole, requiredHeadcount]` tuples. A role
     * without an id is new, so always a change.
     */
    private function rolesChanged(Shift $shift, ShiftInput $input): bool
    {
        $submitted = [];

        foreach ($input->roles as $role) {
            if ($role->id === null) {
                return true;
            }

            $submitted[] = [$role->id, $role->name, $role->admissionRole, $role->requiredHeadcount];
        }

        $stored = ShiftRole::withoutBrandScope()
            ->where('brand_id', $shift->brand_id)
            ->where('shift_id', $shift->id)
            ->get()
            ->map(static fn (ShiftRole $role): array => [$role->id, $role->name, $role->admission_role, $role->required_headcount])
            ->all();

        sort($submitted);
        sort($stored);

        return $submitted !== $stored;
    }

    public function handle(Shift $shift, ShiftInput $input, int $expectedVersion): Shift
    {
        $event = EventSummary::withoutBrandScope()
            ->where('brand_id', $shift->brand_id)
            ->where('event_id', $shift->event_id)
            ->firstOrFail();
        [$start, $end] = $this->window($event, $input);

        return DB::transaction(function () use ($shift, $input, $expectedVersion, $start, $end): Shift {
            $locked = Shift::withoutBrandScope()->whereKey($shift->id)->lockForUpdate()->firstOrFail();

            // Checked before the version: cancelling bumps it, and "cancelled" is the answer the editor needs.
            if ($locked->isCancelled()) {
                throw StaffingRefused::cancelled($locked->id, 'edited');
            }

            if ($locked->version !== $expectedVersion) {
                throw ShiftVersionConflict::for($locked->id, $expectedVersion, $locked->version);
            }

            // Shared lock, like `CreateShift`: `DeleteTeam` takes the team
            // exclusively, so the move waits for it and then finds the team gone
            // (a clean refusal) instead of failing on the foreign key.
            $team = Team::withoutBrandScope()
                ->where('brand_id', $locked->brand_id)
                ->where('event_id', $locked->event_id)
                ->whereKey($input->teamId)
                ->sharedLock()
                ->first() ?? throw TeamGone::for($input->teamId);

            $this->syncRoles($locked, $input);

            $timeOrTeamChanged = ! $locked->starts_at->equalTo($start)
                || ! $locked->ends_at->equalTo($end)
                || $locked->team_id !== $team->id;

            $teamChanged = $locked->team_id !== $team->id;

            $locked->forceFill([
                'team_id' => $team->id,
                'title' => $input->title,
                'starts_at' => $start,
                'ends_at' => $end,
                'version' => $locked->version + 1,
            ])->save();

            // A shift moved to another team takes the cells it made with it:
            // the people on it are in the new team now (#661).
            if ($teamChanged) {
                $crew = new CrewMembership;

                Assignment::withoutBrandScope()
                    ->where('brand_id', $locked->brand_id)
                    ->where('shift_id', $locked->id)
                    ->whereIn('state', array_map(static fn (AssignmentState $state): string => $state->value, CrewMembership::ACTIVE))
                    ->pluck('user_id')
                    ->unique()
                    ->each(fn (mixed $userId) => $crew->reconcile($locked->brand_id, $locked->event_id, (string) $userId));
            }

            if ($timeOrTeamChanged && $locked->isPublished()) {
                $this->announce(new ShiftChanged(
                    shiftId: $locked->id,
                    teamId: $team->id,
                    eventId: $locked->event_id,
                    brandId: $locked->brand_id,
                    startsAt: $start->toIso8601String(),
                    endsAt: $end->toIso8601String(),
                    changedAt: now()->toIso8601String(),
                ));
            }

            $this->announce(new RosterActionRecorded(
                action: 'staffing.shift-updated',
                subjectId: $locked->id,
                brandId: $locked->brand_id,
                actorUserId: null,
                context: ['team_id' => $team->id, 'event_id' => $locked->event_id, 'version' => $locked->version, 'roles' => count($input->roles)],
            ));

            return $locked->refresh();
        });
    }

    /**
     * Removals run before updates and inserts: role names are unique per
     * shift, so a submission that drops "Scanner" and adds a new "Scanner"
     * must free the name before claiming it again.
     */
    private function syncRoles(Shift $shift, ShiftInput $input): void
    {
        try {
            $this->writeRoles($shift, $input);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), RoleNameTaken::CONSTRAINT)) {
                throw RoleNameTaken::onShift($shift->id);
            }

            throw $e;
        }
    }

    private function writeRoles(Shift $shift, ShiftInput $input): void
    {
        $existing = ShiftRole::withoutBrandScope()
            ->where('brand_id', $shift->brand_id)
            ->where('shift_id', $shift->id)
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $submittedIds = [];
        foreach ($input->roles as $role) {
            if ($role->id === null) {
                continue;
            }

            if (! $existing->has($role->id)) {
                throw ShiftRoleGone::for($role->id);
            }

            $submittedIds[] = $role->id;
        }

        foreach ($existing as $row) {
            if (in_array($row->id, $submittedIds, true)) {
                continue;
            }

            if ($row->filledHeadcount() > 0) {
                throw RoleHasAssignments::for($row->id);
            }

            $row->delete();
        }

        foreach ($input->roles as $role) {
            $row = $role->id !== null ? $existing->get($role->id) : null;

            if ($row !== null) {
                if ($role->requiredHeadcount < $row->filledHeadcount()) {
                    throw RoleHasAssignments::for($row->id);
                }

                $row->forceFill([
                    'name' => $role->name,
                    'admission_role' => $role->admissionRole,
                    'required_headcount' => $role->requiredHeadcount,
                ])->save();

                continue;
            }

            $row = new ShiftRole([
                'shift_id' => $shift->id,
                'name' => $role->name,
                'admission_role' => $role->admissionRole,
                'required_headcount' => $role->requiredHeadcount,
            ]);
            $row->forceFill(['brand_id' => $shift->brand_id])->save();
        }
    }
}
