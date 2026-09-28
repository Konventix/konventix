<?php

declare(strict_types=1);

namespace Konventix\Staffing\Http\Controllers\Admin;

use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Staffing\Data\RosterEventData;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Staffing\Queries\RosterQuery;

/**
 * Operator console: the teams of one event (design §4.2, #130). Reading it
 * takes `view-roster`, like the board; the writes (Task 7) take
 * `manage-teams`.
 */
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
}
