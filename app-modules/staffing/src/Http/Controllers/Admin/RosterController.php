<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Queries\RosterQuery;

/**
 * Operator console: the roster board of one event (design §4.1, #130). The
 * capability first (403), then the operator scope and module gate (404).
 *
 * Filters come from the query string: `team` and `day` are ids (one the
 * event does not have is ignored by the query and not echoed back), `gaps` and `mine` are
 * switches that count as on for `1`, `true` or `on`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class RosterController
{
    use ScopesToOperator;

    public function index(Request $request, string $event, RosterQuery $query): Response
    {
        Gate::authorize(Permission::ViewRoster->value);

        $summary = $this->findEventSummary($event);

        $filters = [
            'team' => $this->idParam($request, 'team'),
            'day' => $this->idParam($request, 'day'),
            'gaps' => $this->switchParam($request, 'gaps'),
            'mine' => $this->switchParam($request, 'mine'),
        ];

        // Route middleware already required a signed-in user.
        $viewer = $request->user()?->getAuthIdentifier();
        abort_unless(is_string($viewer), 403);

        $roster = $query->handle($summary, $viewer, $filters);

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
