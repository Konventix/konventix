<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\DeleteTeam;
use Konventix\Staffing\Actions\UpdateTeam;
use Konventix\Staffing\Data\RosterEventData;
use Konventix\Staffing\Data\TeamInput;
use Konventix\Staffing\Exceptions\TeamHasShifts;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Queries\RosterQuery;
use Konventix\Staffing\Roster\RosterAssembler;

/**
 * Operator console: the teams of one event (design §4.2, #130). Reading it
 * takes `view-roster`, like the board; the writes take `manage-teams`.
 *
 * Every write: the event in the console scope (404, after the `view-roster`
 * check of the finder Query), then the team pinned to that event's brand and
 * event (404), then the Action's own capability (403). A refusal comes back as a validation error, success as a toast and `back()`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class TeamController
{
    use ScopesToOperator;

    public function index(string $event, ActionDispatcher $dispatcher, RosterAssembler $assembler): Response
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $teams = $dispatcher->query(RosterQuery::class, $summary)->get();

        return Inertia::render('admin/staffing/Teams', [
            'event' => RosterEventData::fromSummary($summary)->toArray(),
            'teams' => array_map(static fn ($team): array => $team->toArray(), $assembler->teamRows($teams)),
            'canManageTeams' => $dispatcher->can(CreateTeam::class, $summary),
        ]);
    }

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $input = TeamInput::validateAndCreate($request->all());

        $this->guardUniqueName(fn () => $dispatcher->dispatch(CreateTeam::class, $summary, $input->name, $input->area, $input->requiresApproval));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team created.')]);

        return back();
    }

    public function update(Request $request, string $event, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveTeam($dispatcher, $summary, $team);
        $input = TeamInput::validateAndCreate($request->all());

        $this->guardUniqueName(fn () => $dispatcher->dispatch(UpdateTeam::class, $model, $input->name, $input->area, $input->requiresApproval));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team saved.')]);

        return back();
    }

    public function destroy(string $event, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = $this->resolveTeam($dispatcher, $summary, $team);

        try {
            $dispatcher->dispatch(DeleteTeam::class, $model);
        } catch (TeamHasShifts) {
            throw ValidationException::withMessages(['team' => __('Delete the team\'s shifts first.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Team deleted.')]);

        return back();
    }

    /**
     * Team names are unique per event (`teams_brand_id_event_id_name_unique`);
     * a clash is the editor's to fix, not a 500. The Actions write inside
     * their own transaction, so the failed statement is already rolled back
     * (to a savepoint when a caller holds one) when it reaches here.
     *
     * @param  Closure(): mixed  $write
     *
     * @throws ValidationException
     */
    private function guardUniqueName(Closure $write): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'teams_brand_id_event_id_name_unique')) {
                throw ValidationException::withMessages(['name' => __('This event already has a team of that name.')]);
            }

            throw $e;
        }
    }
}
