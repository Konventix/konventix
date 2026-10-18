<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Queries\RosterQuery;
use Konventix\Staffing\Roster\RosterAssembler;

/**
 * Operator console: the roster board of one event (design §4.1, #130). The
 * `view-roster` check of the finder Query first (403), then the operator scope and module gate (404).
 *
 * Filters come from the query string: `team` and `day` are ids (one the
 * event does not have is ignored by the query and not echoed back), `gaps` and `mine` are
 * switches that count as on for `1`, `true` or `on`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class RosterController
{
    use ScopesToOperator;

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, RosterAssembler $assembler): Response
    {
        $summary = $this->resolveEventSummary($dispatcher, $event);

        $filters = [
            'team' => $this->idParam($request, 'team'),
            'day' => $this->idParam($request, 'day'),
            'gaps' => $this->switchParam($request, 'gaps'),
            'mine' => $this->switchParam($request, 'mine'),
        ];

        $teams = $dispatcher->query(RosterQuery::class, $summary)->get();

        // Route middleware already required a signed-in user.
        $viewer = Actor::fromPrincipal($request->user() ?? abort(401));

        $roster = $assembler->assemble($viewer, $summary, $teams, $filters);

        // Echo only what narrowed the board: an id the event does not have
        // is not an active filter.
        $teamIds = array_map(static fn ($team): string => $team->id, $roster->teams);
        $dayIds = array_map(static fn ($day): string => $day->dayId, $roster->event->days);
        $filters['team'] = in_array($filters['team'], $teamIds, true) ? $filters['team'] : null;
        $filters['day'] = in_array($filters['day'], $dayIds, true) ? $filters['day'] : null;

        return Inertia::render('admin/staffing/Roster', [
            'roster' => $roster->toArray(),
            'filters' => $filters,
        ]);
    }

    private function idParam(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function switchParam(Request $request, string $key): bool
    {
        $value = $request->query($key);

        return is_string($value) && in_array(strtolower($value), ['1', 'true', 'on'], true);
    }
}
