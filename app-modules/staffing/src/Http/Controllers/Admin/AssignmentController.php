<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Actions\AssignShiftRole;
use Konventix\Staffing\Actions\ClaimShiftRole;
use Konventix\Staffing\Actions\ConfirmAssignment;
use Konventix\Staffing\Actions\DeclineAssignment;
use Konventix\Staffing\Actions\ReleaseAssignment;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Exceptions\ShiftRoleUnavailableException;
use Konventix\Staffing\Exceptions\StaffingRefused;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ResolvesActor;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\StafferMembership;
use Konventix\Staffing\Models\StafferProfile;

/**
 * Operator console: who is on which shift (design §4.4–4.5, #130).
 *
 * A lead's half — assign, confirm, decline, release, and the member search
 * behind the assign picker — takes `manage-assignments`. The self-service
 * half is a helper's: `take` needs `claim-own-shifts`, and giving a shift
 * back is `AssignmentPolicy::giveBack`, which also asks that the user holds
 * the row — so there the row is loaded before the check, still inside the
 * console scope.
 *
 * Every write: the capability (403), then the event in the console scope
 * (404), then the role or assignment pinned to that event (404). The actor
 * of every Action is the request's user, never null.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class AssignmentController
{
    use ResolvesActor;
    use ScopesToOperator;

    public function assign(Request $request, string $event, string $role, AssignShiftRole $assignShiftRole): RedirectResponse
    {
        Gate::authorize(Permission::ManageAssignments->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findShiftRole($summary, $role);
        $validated = $request->validate(['userId' => ['required', 'ulid']]);
        $userId = (string) $validated['userId'];

        // Only the event brand's members are assignable — the picker offers
        // no one else, and a hand-crafted id must not put a stranger on the
        // crew (or on the public crew section).
        if (! StafferMembership::withoutBrandScope()->where('brand_id', $summary->brand_id)->where('user_id', $userId)->exists()) {
            throw ValidationException::withMessages(['userId' => __('That person is not a member of this brand.')]);
        }

        try {
            $assignShiftRole->handle($model, $userId, self::actor($request));
        } catch (ShiftRoleUnavailableException $refusal) {
            throw ValidationException::withMessages(['userId' => self::refusal($refusal, onBehalf: true)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Assigned.')]);

        return back();
    }

    public function take(Request $request, string $event, string $role, ClaimShiftRole $claimShiftRole): RedirectResponse
    {
        Gate::authorize(Permission::ClaimOwnShifts->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findShiftRole($summary, $role);

        try {
            $assignment = $claimShiftRole->handle($model, self::actor($request));
        } catch (ShiftRoleUnavailableException $refusal) {
            throw ValidationException::withMessages(['role' => self::refusal($refusal)]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $assignment->state === AssignmentState::Offered
            ? __('Requested. A lead confirms it.')
            : __('You are on this shift.')]);

        return back();
    }

    public function confirm(Request $request, string $event, string $assignment, ConfirmAssignment $confirmAssignment): RedirectResponse
    {
        Gate::authorize(Permission::ManageAssignments->value);

        $model = $this->findAssignment($this->findEventSummary($event), $assignment);
        $this->refuseUnlessOpen($model, AssignmentState::Accepted);

        try {
            $confirmAssignment->handle($model, self::actor($request));
        } catch (ShiftRoleUnavailableException $refusal) {
            throw ValidationException::withMessages(['assignment' => self::refusal($refusal)]);
        } catch (StaffingRefused) {
            throw ValidationException::withMessages(['assignment' => __('This request is no longer open.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Confirmed.')]);

        return back();
    }

    public function decline(Request $request, string $event, string $assignment, DeclineAssignment $declineAssignment): RedirectResponse
    {
        Gate::authorize(Permission::ManageAssignments->value);

        $model = $this->findAssignment($this->findEventSummary($event), $assignment);
        $this->refuseUnlessOpen($model, AssignmentState::Declined);

        try {
            $declineAssignment->handle($model, self::actor($request));
        } catch (StaffingRefused) {
            throw ValidationException::withMessages(['assignment' => __('This request is no longer open.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Declined.')]);

        return back();
    }

    public function release(Request $request, string $event, string $assignment, ReleaseAssignment $releaseAssignment): RedirectResponse
    {
        Gate::authorize(Permission::ManageAssignments->value);

        $model = $this->findAssignment($this->findEventSummary($event), $assignment);

        // Releasing twice is a no-op in the Action; the toast must not claim a change.
        $wasLive = $model->state->occupiesSlot();

        $releaseAssignment->handle($model, actorUserId: self::actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => $wasLive
            ? __('Released.')
            : __('This slot was already released.')]);

        return back();
    }

    public function giveBack(Request $request, string $event, string $assignment, ReleaseAssignment $releaseAssignment): RedirectResponse
    {
        $model = $this->findAssignment($this->findEventSummary($event), $assignment);

        Gate::authorize('giveBack', $model);

        $releaseAssignment->handle($model, actorUserId: self::actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Shift given back.')]);

        return back();
    }

    /**
     * The assign picker's search: up to 20 of the event brand's members whose
     * name, handle or email matches. Email is searched, never returned.
     */
    public function members(Request $request, string $event): JsonResponse
    {
        Gate::authorize(Permission::ManageAssignments->value);

        $summary = $this->findEventSummary($event);
        $validated = $request->validate(['search' => ['nullable', 'string', 'max:80']]);
        $term = trim((string) ($validated['search'] ?? ''));

        if ($term === '') {
            return response()->json([]);
        }

        $pattern = '%'.addcslashes($term, '\\%_').'%';
        $ids = StafferMembership::withoutBrandScope()->where('brand_id', $summary->brand_id)->select('user_id');
        $rows = StafferProfile::query()->whereIn('id', $ids)
            ->where(fn ($q) => $q->where('display_name', 'ilike', $pattern)->orWhere('username', 'ilike', $pattern)->orWhere('email', 'ilike', $pattern))
            ->orderBy('display_name')->limit(20)->get(['id', 'display_name', 'username']);

        return response()->json($rows->map(static fn (StafferProfile $profile): array => [
            'userId' => $profile->id,
            'displayName' => $profile->display_name,
            'username' => $profile->username,
        ])->values()->all());
    }

    /**
     * Confirm and decline answer an offer. `$settled` is the state the
     * Action treats as already done (idempotent); anything else is no longer
     * an open request. It runs outside the lock: a change that wins the race
     * reaches the controller as the Action's `StaffingRefused`, answered in
     * the same words.
     *
     * @throws ValidationException
     */
    private function refuseUnlessOpen(Assignment $assignment, AssignmentState $settled): void
    {
        if ($assignment->state !== AssignmentState::Offered && $assignment->state !== $settled) {
            throw ValidationException::withMessages(['assignment' => __('This request is no longer open.')]);
        }
    }

    /**
     * @param  bool  $onBehalf  a lead places someone else, so "you" would be wrong
     */
    private static function refusal(ShiftRoleUnavailableException $refusal, bool $onBehalf = false): string
    {
        return match ($refusal->reason) {
            ShiftRoleUnavailableException::REASON_FULL => __('This role is already full.'),
            ShiftRoleUnavailableException::REASON_NOT_PUBLISHED => __('This shift is not published yet.'),
            ShiftRoleUnavailableException::REASON_CANCELLED => __('This shift is cancelled.'),
            default => $onBehalf
                ? __('That person already holds a slot on this shift.')
                : __('You already hold a slot on this shift.'),
        };
    }
}
