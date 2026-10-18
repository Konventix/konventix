<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Staffing\Actions\CancelShift;
use Konventix\Staffing\Actions\CreateShift;
use Konventix\Staffing\Actions\PublishShift;
use Konventix\Staffing\Actions\UpdateShift;
use Konventix\Staffing\Data\ShiftInput;
use Konventix\Staffing\Data\ShiftRoleInput;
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

/**
 * Operator console: shift writes of one event (design §4.3, §4.6, #130).
 * Dispatcher-only (ADR-0015, addendum §5): the event, team and shift are read
 * through the finder Queries (`view-roster`, then 404 outside the console
 * scope), the writes go through the Actions, which carry `manage-shifts` and
 * — for roles given or changed — `manage-shift-roles` (spec §5) in their
 * `authorize()`; a refusal there is a 403.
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

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $input = ShiftInput::from($request->validate(self::rules()));
        $team = $this->resolveTeam($dispatcher, $summary, $input->teamId);

        try {
            $dispatcher->dispatch(CreateShift::class, $summary, $team, $input);
        } catch (ShiftOutsideEventSpan) {
            throw ValidationException::withMessages(['startsAt' => __('The shift lies outside the event.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift created.')]);

        return back();
    }

    public function update(Request $request, string $event, string $shift, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveShift($dispatcher, $summary, $shift);
        $validated = $request->validate([...self::rules(), 'version' => ['required', 'integer', 'min:1']]);
        $input = ShiftInput::from($validated);

        $this->refuseCancelled($model);

        try {
            $dispatcher->dispatch(UpdateShift::class, $model, $input, (int) $validated['version']);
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

    public function publish(Request $request, string $event, string $shift, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveShift($dispatcher, $summary, $shift);
        $this->refuseCancelled($model);

        try {
            $dispatcher->dispatch(PublishShift::class, $model, self::actor($request));
        } catch (StaffingRefused) {
            throw ValidationException::withMessages(['shift' => __('This shift is cancelled.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift published.')]);

        return back();
    }

    public function cancel(Request $request, string $event, string $shift, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveShift($dispatcher, $summary, $shift);

        $dispatcher->dispatch(CancelShift::class, $model, self::actor($request));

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
