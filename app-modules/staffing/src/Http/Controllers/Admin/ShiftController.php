<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Database\QueryException;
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
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\Shift;

/**
 * Operator console: shift writes of one event (design §4.3, §4.6, #130), all
 * under `manage-shifts`. The capability first (403), then the event in the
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
    use ScopesToOperator;

    public function store(Request $request, string $event, CreateShift $createShift): RedirectResponse
    {
        Gate::authorize(Permission::ManageShifts->value);

        $summary = $this->findEventSummary($event);
        $input = ShiftInput::from($request->validate(self::rules()));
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
        $this->refuseCancelled($model);

        try {
            $updateShift->handle($model, ShiftInput::from($validated), (int) $validated['version']);
        } catch (ShiftVersionConflict) {
            throw ValidationException::withMessages(['version' => __('Changed by someone else, reloaded.')]);
        } catch (RoleHasAssignments) {
            throw ValidationException::withMessages(['roles' => __('A role still has people on it.')]);
        } catch (ShiftOutsideEventSpan) {
            throw ValidationException::withMessages(['startsAt' => __('The shift lies outside the event.')]);
        } catch (QueryException $e) {
            // Names swapped between two roles pass `distinct` but collide
            // row by row as `syncRoles()` renames them in turn.
            if (str_contains($e->getMessage(), 'shift_roles_shift_id_name_unique')) {
                throw ValidationException::withMessages(['roles' => __('Two roles of a shift cannot share a name.')]);
            }

            throw $e;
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

        $publishShift->handle($model, self::actor($request));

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

        foreach (ShiftRoleInput::rules() as $field => $rule) {
            $key = "roles.*.{$field}";
            $rules[$key] = [...$rule, ...($rules[$key] ?? [])];
        }

        return $rules;
    }

    /**
     * A cancelled shift is final: publishing or editing it is refused in the
     * editor's words rather than by the Action's exception.
     *
     * @throws ValidationException
     */
    private function refuseCancelled(Shift $shift): void
    {
        if ($shift->isCancelled()) {
            throw ValidationException::withMessages(['shift' => __('This shift is cancelled.')]);
        }
    }

    private static function actor(Request $request): string
    {
        return (string) ($request->user() ?? abort(401))->getAuthIdentifier();
    }
}
