<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Konventix\Admission\Actions\AssignHolder;
use Konventix\Admission\Actions\UnassignHolder;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Exceptions\HolderChangeRefusedException;
use Konventix\Admission\Queries\ManagedAdmissionQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The manager's two holder actions on one of their admissions (#292 §4.3):
 * "this one is mine" and "take it back". Ownership is the whole
 * authorisation and lives in `ManagedAdmissionQuery`: a ticket somebody
 * else bought — the holder's own included — answers 404 (ADR-0015 R4,
 * addendum §5 #2). The Actions decide everything else and their refusals
 * come back as a form error the ticket manager shows under the row — a
 * locked ticket's (ADR-0085) naming what holds it, and an event that is over
 * (D-ADM-10, ADR-0092) saying so.
 *
 * `store()` passes the manager's own id and nothing else (§12 point 4):
 * the request carries no holder, so a manager cannot name a third person
 * without that person claiming for themselves.
 */
final class HolderController
{
    public function store(Request $request, string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $managed = $dispatcher->query(ManagedAdmissionQuery::class)->whereKey($admission)->firstOrFail();
        $userId = (string) $request->user()->getAuthIdentifier();

        try {
            $dispatcher->dispatch(AssignHolder::class, $managed, $userId, AssignHolder::ACTOR_MANAGER, $userId);
        } catch (HolderChangeRefusedException|AdmissionLockedException|EventClosedException $exception) {
            throw ValidationException::withMessages(['holder' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('This ticket is now yours.')]);

        return back();
    }

    public function destroy(Request $request, string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $managed = $dispatcher->query(ManagedAdmissionQuery::class)->whereKey($admission)->firstOrFail();
        $userId = (string) $request->user()->getAuthIdentifier();

        try {
            $dispatcher->dispatch(UnassignHolder::class, $managed, UnassignHolder::ACTOR_MANAGER, $userId, UnassignHolder::REASON_MANAGER);
        } catch (HolderChangeRefusedException|AdmissionLockedException|EventClosedException $exception) {
            throw ValidationException::withMessages(['holder' => $exception->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The ticket is unassigned again.')]);

        return back();
    }
}
