<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeleteTeam;
use Konventix\Staffing\Actions\UpdateTeam;
use Konventix\Staffing\Data\RosterEventData;
use Konventix\Staffing\Data\TeamInput;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Queries\RosterQuery;

/**
 * Operator console: the teams of one event (design §4.2, #130). Reading it
 * takes `view-roster`, like the board; the writes take `manage-teams`.
 *
 * Every write: the capability (403), then the event in the console scope
 * (404), then the team pinned to that event's brand and event (404). A
 * refusal comes back as a validation error, success as a toast and `back()`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class TeamController
{
    use ScopesToOperator;

    public function index(string $event, RosterQuery $query): Response
    {
        Gate::authorize(Permission::ViewRoster->value);

        $summary = $this->findEventSummary($event);

        return Inertia::render('admin/staffing/Teams', [
            'event' => RosterEventData::fromSummary($summary)->toArray(),
            'teams' => array_map(static fn ($team): array => $team->toArray(), $query->teams($summary)),
            'canManageTeams' => Gate::allows(Permission::ManageTeams->value),
        ]);
    }

    public function store(Request $request, string $event, CreateTeam $createTeam): RedirectResponse
    {
        Gate::authorize(Permission::ManageTeams->value);

        $summary = $this->findEventSummary($event);
        $input = TeamInput::validateAndCreate($request->all());

        $this->guardUniqueName(fn (): Team => $createTeam->handle($summary, $input->name, $input->area, $input->requiresApproval));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team created.')]);

        return back();
    }

    public function update(Request $request, string $event, string $team, UpdateTeam $updateTeam): RedirectResponse
    {
        Gate::authorize(Permission::ManageTeams->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findTeam($summary, $team);
        $input = TeamInput::validateAndCreate($request->all());

        $this->guardUniqueName(fn (): Team => $updateTeam->handle($model, $input->name, $input->area, $input->requiresApproval));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team saved.')]);

        return back();
    }

    public function destroy(string $event, string $team, DeleteTeam $deleteTeam): RedirectResponse
    {
        Gate::authorize(Permission::ManageTeams->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findTeam($summary, $team);

        try {
            $deleteTeam->handle($model);
        } catch (TeamHasShifts) {
            throw ValidationException::withMessages(['team' => __('Delete the team\'s shifts first.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team deleted.')]);

        return back();
    }

    /**
     * Team names are unique per event (`teams_brand_id_event_id_name_unique`);
     * a clash is the editor's to fix, not a 500.
     *
     * @param  Closure(): Team  $write
     *
     * @throws ValidationException
     */
    private function guardUniqueName(Closure $write): void
    {
        try {
            // Its own transaction, so the failed statement rolls back to a
            // savepoint when a caller already holds one.
            DB::transaction($write);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'teams_brand_id_event_id_name_unique')) {
                throw ValidationException::withMessages(['name' => __('This event already has a team of that name.')]);
            }

            throw $e;
        }
    }
}
