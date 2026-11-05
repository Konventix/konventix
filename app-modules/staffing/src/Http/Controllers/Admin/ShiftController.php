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
use Konventix\Staffing\Exceptions\RoleHasAssignments;
use Konventix\Staffing\Exceptions\RoleNameTaken;
use Konventix\Staffing\Exceptions\ShiftOutsideEventSpan;
use Konventix\Staffing\Exceptions\ShiftRoleGone;
use Konventix\Staffing\Exceptions\ShiftVersionConflict;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ResolvesActor;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Http\Refusals;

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
        $input = ShiftInput::from($request->validate(ShiftInput::requestRules()));
        $team = $this->resolveTeam($dispatcher, $summary, $input->teamId);

        try {
            $dispatcher->dispatch(CreateShift::class, $summary, $team, $input);
        } catch (ShiftOutsideEventSpan $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift created.')]);

        return back();
    }

    public function update(Request $request, string $event, string $shift, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveShift($dispatcher, $summary, $shift);
        $validated = $request->validate([...ShiftInput::requestRules(), 'version' => ['required', 'integer', 'min:1']]);
        $input = ShiftInput::from($validated);

        try {
            $dispatcher->dispatch(UpdateShift::class, $model, $input, (int) $validated['version']);
        } catch (ShiftVersionConflict|ShiftRoleGone) {
            throw ValidationException::withMessages(['version' => __('Changed by someone else, reloaded.')]);
        } catch (StaffingRefused|RoleHasAssignments|ShiftOutsideEventSpan|TeamGone|RoleNameTaken $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift saved.')]);

        return back();
    }

    public function publish(Request $request, string $event, string $shift, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveShift($dispatcher, $summary, $shift);

        try {
            $dispatcher->dispatch(PublishShift::class, $model, self::actor($request));
        } catch (StaffingRefused $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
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
}
