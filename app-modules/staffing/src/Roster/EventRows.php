<?php

declare(strict_types=1);

namespace Konventix\Staffing\Roster;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\ShiftRole;
use Konventix\Staffing\Models\Team;
use Konventix\Staffing\Queries\AssignmentsQuery;
use Konventix\Staffing\Queries\CrewMembersQuery;
use Konventix\Staffing\Queries\EventSummaryQuery;
use Konventix\Staffing\Queries\ShiftRolesQuery;
use Konventix\Staffing\Queries\ShiftsQuery;
use Konventix\Staffing\Queries\TeamsQuery;

/**
 * The finders every Staffing surface shares: the operator console
 * (`ScopesToOperator`) and the token API (`Api\ResolvesEventRows`) both load
 * an event, and the team, shift, role or assignment below it, through here, so
 * "a row of another event or brand does not exist" is decided in one place.
 *
 * Each lookup goes through a finder Query (`view-roster`, then the console
 * scope, ADR-0015 "Reads") and pins the row to the event's brand and event; a
 * miss is a 404 and never says whether the row exists elsewhere. Roles and
 * assignments carry no `event_id`, so the event is pinned through its shifts.
 * What the caller still owes is the module gate for the brand (the console
 * and the API answer it differently).
 */
final readonly class EventRows
{
    public function __construct(private ActionDispatcher $dispatcher) {}

    /**
     * The event as Staffing knows it, among `$brandIds`, or 404.
     *
     * @param  list<string>  $brandIds
     */
    public function event(array $brandIds, string $event): EventSummary
    {
        $summary = $this->dispatcher->query(EventSummaryQuery::class, $brandIds)
            ->where('event_id', $event)
            ->first();

        abort_if($summary === null, 404);

        return $summary;
    }

    public function team(EventSummary $summary, string $team): Team
    {
        return $this->dispatcher->query(TeamsQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->findOrFail($team);
    }

    public function crewMember(EventSummary $summary, string $member): CrewMember
    {
        return $this->dispatcher->query(CrewMembersQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->findOrFail($member);
    }

    public function shift(EventSummary $summary, string $shift): Shift
    {
        return $this->dispatcher->query(ShiftsQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->findOrFail($shift);
    }

    public function shiftRole(EventSummary $summary, string $role): ShiftRole
    {
        return $this->dispatcher->query(ShiftRolesQuery::class, [$summary->brand_id])
            ->whereIn('shift_id', $this->shiftIds($summary))
            ->findOrFail($role);
    }

    public function assignment(EventSummary $summary, string $assignment): Assignment
    {
        return $this->dispatcher->query(AssignmentsQuery::class, [$summary->brand_id])
            ->whereIn('shift_id', $this->shiftIds($summary))
            ->findOrFail($assignment);
    }

    /**
     * @return Builder<Shift>
     */
    private function shiftIds(EventSummary $summary): Builder
    {
        return $this->dispatcher->query(ShiftsQuery::class, [$summary->brand_id])
            ->where('event_id', $summary->event_id)
            ->select('id');
    }
}
