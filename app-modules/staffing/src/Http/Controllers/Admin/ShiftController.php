<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\UpdateShift;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Data\ShiftRoleInput;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Exceptions\RoleHasAssignments;
use Konventix\Staffing\Exceptions\RoleNameTaken;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftRoleGone;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ResolvesActor;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;

/**
 * Operator console: shift writes of one event (design §4.3, §4.6, #130), all
 * under `manage-shifts`; creating roles or changing a shift's roles also
 * takes `manage-shift-roles` (spec §5). The capability first (403), then the event in the
 * console scope (404), then the shift — or the submitted team — pinned to
 * that event's brand and event (404).
 *
 * It only translates: the Actions decide, and their refusals come back as
 * one sentence under the field the editor shows it on. An edit names the
 * version it was made against, and a stale one is refused under `version`
 * rather than merged (the optimistic lock of design §4.6).
 */
final class ShiftController
{
    use ResolvesActor;
    use ScopesToOperator;

    public function store(Request $request, string $event, CreateShift $createShift): RedirectResponse
    {
        Gate::authorize(Permission::ManageShifts->value);

        $summary = $this->findEventSummary($event);
        $input = ShiftInput::from($request->validate(self::rules()));

        // Spec §5: the roles list is `manage-shift-roles`' — a planner
        // without it creates a shift with no roles.
        if ($input->roles !== []) {
            Gate::authorize(Permission::ManageShiftRoles->value);
        }

        $team = $this->findTeam($summary, $input->teamId);

        try {
            $createShift->handle($summary, $team, $input);
        } catch (ShiftOutsideEventSpan) {
            throw ValidationException::withMessages(['startsAt' => __('The shift lies outside the event.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift created.')]);

        return back();
    }

    public function update(Request $request, string $event, string $shift, UpdateShift $updateShift): RedirectResponse
    {
        Gate::authorize(Permission::ManageShifts->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findShift($summary, $shift);
        $validated = $request->validate([...self::rules(), 'version' => ['required', 'integer', 'min:1']]);
        $input = ShiftInput::from($validated);

        // Spec §5: without `manage-shift-roles` the roles must come back
        // exactly as stored — the editor then shows them read-only.
        // The version first: someone saving from a stale roster is told so,
        // not that they may not change roles.
        if (self::rolesChanged($model, $input) && ! Gate::allows(Permission::ManageShiftRoles->value)) {
            if ($model->version !== (int) $validated['version']) {
                throw ValidationException::withMessages(['version' => __('Changed by someone else, reloaded.')]);
            }

            Gate::authorize(Permission::ManageShiftRoles->value);
        }

        $this->refuseCancelled($model);

        try {
            $updateShift->handle($model, $input, (int) $validated['version']);
        } catch (StaffingRefused) {
            throw ValidationException::withMessages(['shift' => __('This shift is cancelled.')]);
        } catch (ShiftVersionConflict) {
            throw ValidationException::withMessages(['version' => __('Changed by someone else, reloaded.')]);
        } catch (RoleHasAssignments) {
            throw ValidationException::withMessages(['roles' => __('A role still has people on it.')]);
        } catch (ShiftOutsideEventSpan) {
            throw ValidationException::withMessages(['startsAt' => __('The shift lies outside the event.')]);
        } catch (ShiftRoleGone) {
            throw ValidationException::withMessages(['version' => __('Changed by someone else, reloaded.')]);
        } catch (TeamGone) {
            throw ValidationException::withMessages(['teamId' => __('That team no longer exists.')]);
        } catch (RoleNameTaken) {
            // Names swapped between two roles pass `distinct` but collide
            // row by row as the Action renames them in turn.
            throw ValidationException::withMessages(['roles' => __('Two roles of a shift cannot share a name.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift saved.')]);

        return back();
    }

    public function publish(Request $request, string $event, string $shift, PublishShift $publishShift): RedirectResponse
    {
        Gate::authorize(Permission::ManageShifts->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findShift($summary, $shift);
        $this->refuseCancelled($model);

        try {
            $publishShift->handle($model, self::actor($request));
        } catch (StaffingRefused) {
            throw ValidationException::withMessages(['shift' => __('This shift is cancelled.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift published.')]);

        return back();
    }

    public function cancel(Request $request, string $event, string $shift, CancelShift $cancelShift): RedirectResponse
    {
        Gate::authorize(Permission::ManageShifts->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findShift($summary, $shift);

        $cancelShift->handle($model, self::actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift cancelled.')]);

        return back();
    }

    /**
     * `ShiftInput`'s rules with `ShiftRoleInput`'s lifted onto `roles.*.`
     * (ADR-0009, Agenda's pattern), so an error keys to the row it belongs
     * to. A key both define keeps both lists.
     *
     * @return array<string, list<string>>
     */
    private static function rules(): array
    {
        $rules = ShiftInput::rules();
        // Role names are unique per shift (`shift_roles_shift_id_name_unique`).
        // It lives here, not in `ShiftInput::rules()`: `distinct` on a wildcard
        // key only means something in the lifted form rules, and would be a
        // trap for anything validating the Data class on its own.
        $rules['roles.*.name'] = ['distinct'];

        foreach (ShiftRoleInput::rules() as $field => $rule) {
            $key = "roles.*.{$field}";
            $rules[$key] = [...$rule, ...($rules[$key] ?? [])];
        }

        return $rules;
    }

    /**
     * Whether the submitted roles differ from the stored ones, compared as
     * sorted `[id, name, admissionRole, requiredHeadcount]` tuples. A role
     * without an id is new, so always a change.
     */
    private static function rolesChanged(Shift $shift, ShiftInput $input): bool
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

    /**
     * A cancelled shift is final: publishing or editing it is refused in the
     * editor's words. This pre-check runs outside the lock; a cancel that
     * wins the race arrives as the Action's `StaffingRefused`, answered alike.
     *
     * @throws ValidationException
     */
    private function refuseCancelled(Shift $shift): void
    {
        if ($shift->isCancelled()) {
            throw ValidationException::withMessages(['shift' => __('This shift is cancelled.')]);
        }
    }
}
