<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Actions\AddCrewMember;
use Konventix\Staffing\Actions\CreateTeam;
use Konventix\Staffing\Actions\RemoveCrewFromTeam;
use Konventix\Staffing\Actions\RemoveCrewMember;
use Konventix\Staffing\Actions\SetCrewSeat;
use Konventix\Staffing\Actions\SetCrewTeamFunction;
use Konventix\Staffing\Data\RosterEventData;
use Konventix\Staffing\Exceptions\CrewTeamHeldByShifts;
use Konventix\Staffing\Exceptions\NotABrandMember;
use Konventix\Staffing\Exceptions\SeatCategoryGone;
use Konventix\Staffing\Exceptions\TeamGone;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ResolvesActor;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Http\Refusals;
use Konventix\Staffing\Roster\CrewMatrixAssembler;
use Konventix\Staffing\Roster\EventRows;

/**
 * Operator console: the crew list of one event as a matrix (#661). Reading it
 * takes `view-roster`; every write takes `manage-assignments`, as putting a
 * person on a shift does (no new capability, decision of #661).
 *
 * Every write: the event in the console scope (404, after the finder Query's
 * `view-roster` check), then the crew list row and the team pinned to that
 * event (404), then the Action. A refusal comes back as a validation error,
 * success as a toast and `back()`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CrewController
{
    use ResolvesActor;
    use ScopesToOperator;

    public function index(string $event, ActionDispatcher $dispatcher, CrewMatrixAssembler $assembler): Response
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $matrix = $assembler->matrix($summary);

        return Inertia::render('admin/staffing/Crew', [
            'event' => RosterEventData::fromSummary($summary)->toArray(),
            'teams' => array_map(static fn ($team): array => $team->toArray(), $matrix->teams),
            'members' => array_map(static fn ($row): array => $row->toArray(), $matrix->members),
            'seatCategories' => array_map(static fn ($category): array => $category->toArray(), $matrix->seatCategories),
            'canManageCrew' => $dispatcher->can(AddCrewMember::class, $summary),
            'canManageTeams' => $dispatcher->can(CreateTeam::class, $summary),
        ]);
    }

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $userId = (string) $request->validate(['userId' => ['required', 'ulid']])['userId'];

        try {
            $dispatcher->dispatch(AddCrewMember::class, $summary, $userId, self::actor($request));
        } catch (NotABrandMember $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Added to the crew.')]);

        return back();
    }

    public function destroy(Request $request, string $event, string $member, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = (new EventRows($dispatcher))->crewMember($summary, $member);

        $dispatcher->dispatch(RemoveCrewMember::class, $model, self::actor($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Removed from the crew.')]);

        return back();
    }

    public function setFunction(Request $request, string $event, string $member, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $rows = new EventRows($dispatcher);
        $model = $rows->crewMember($summary, $member);
        $teamModel = $rows->team($summary, $team);
        $validated = $request->validate(['function' => ['nullable', 'string', 'max:'.SetCrewTeamFunction::FUNCTION_MAX]]);

        try {
            $dispatcher->dispatch(SetCrewTeamFunction::class, $model, $teamModel, $validated['function'] ?? null, self::actor($request));
        } catch (TeamGone $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    /**
     * One person's seat (#803): a category of the event, or empty to take it back.
     */
    public function setSeat(Request $request, string $event, string $member, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $model = (new EventRows($dispatcher))->crewMember($summary, $member);
        $validated = $request->validate(['resourceTypeId' => ['nullable', 'ulid']]);

        try {
            $dispatcher->dispatch(SetCrewSeat::class, $model, $validated['resourceTypeId'] ?? null, self::actor($request));
        } catch (SeatCategoryGone $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    /**
     * "Give a seat" for the selected rows (#803): all or none. Every row is
     * pinned to the event first (404 for a foreign one), then the Action runs
     * per person in one transaction, so a refused category changes nobody.
     */
    public function setSeats(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $validated = $request->validate([
            'memberIds' => ['required', 'array', 'min:1', 'max:500'],
            'memberIds.*' => ['required', 'ulid', 'distinct'],
            'resourceTypeId' => ['nullable', 'ulid'],
        ]);
        $rows = new EventRows($dispatcher);
        $models = array_map(static fn (string $id) => $rows->crewMember($summary, $id), array_values($validated['memberIds']));

        try {
            DB::transaction(function () use ($dispatcher, $models, $validated, $request): void {
                foreach ($models as $model) {
                    $dispatcher->dispatch(SetCrewSeat::class, $model, $validated['resourceTypeId'] ?? null, self::actor($request));
                }
            });
        } catch (SeatCategoryGone $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    public function clearTeam(Request $request, string $event, string $member, string $team, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);
        $rows = new EventRows($dispatcher);

        try {
            $dispatcher->dispatch(RemoveCrewFromTeam::class, $rows->crewMember($summary, $member), $rows->team($summary, $team), self::actor($request));
        } catch (CrewTeamHeldByShifts $refusal) {
            throw Refusals::validation($refusal) ?? $refusal;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Taken out of the team.')]);

        return back();
    }
}
