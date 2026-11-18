<?php

declare(strict_types=1);

namespace Konventix\Staffing\Roster;

use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Seating\SeatCategories;
use Konventix\Staffing\Crew\CrewMembership;
use Konventix\Staffing\Data\CrewCellData;
use Konventix\Staffing\Data\CrewMatrixData;
use Konventix\Staffing\Data\CrewRowData;
use Konventix\Staffing\Data\CrewSeatCategoryData;
use Konventix\Staffing\Data\RosterTeamData;
use Konventix\Staffing\Enums\AssignmentState;
use Konventix\Staffing\Models\Assignment;
use Konventix\Staffing\Models\CrewMember;
use Konventix\Staffing\Models\CrewTeamMembership;
use Konventix\Staffing\Models\EventSummary;
use Konventix\Staffing\Models\Shift;
use Konventix\Staffing\Models\StafferProfile;
use Konventix\Staffing\Queries\CrewMembersQuery;
use Konventix\Staffing\Queries\RosterQuery;

/**
 * The crew matrix of one event (#661), assembled from the finder Queries the
 * console and the token API share (`view-roster`, then the console scope):
 * the teams (with their cell counts), the crew list rows, and four more reads
 * whatever the size of the event: all cells, the profiles of the people, and
 * the number of active shifts of each. Reads with `withoutBrandScope()` plus
 * explicit `brand_id`/`event_id` predicates (ADR-0010).
 *
 * Rows are sorted by name, then id; a person whose profile is missing reads as
 * an unnamed account rather than vanishing from the list.
 */
final readonly class CrewMatrixAssembler
{
    public function __construct(private ActionDispatcher $dispatcher) {}

    public function matrix(EventSummary $event): CrewMatrixData
    {
        $teams = $this->dispatcher->query(RosterQuery::class, $event)->get();
        $members = $this->dispatcher->query(CrewMembersQuery::class, [$event->brand_id])
            ->where('event_id', $event->event_id)
            ->get();

        return new CrewMatrixData(
            teams: array_values($teams->map(RosterTeamData::fromTeam(...))->all()),
            members: $this->rows($event, array_values($members->all())),
            seatCategories: $this->seatCategories($event),
        );
    }

    /**
     * The event's seating categories, through Platform's contract (#803).
     *
     * @return list<CrewSeatCategoryData>
     */
    public function seatCategories(EventSummary $event): array
    {
        $categories = [];

        foreach (app(SeatCategories::class)->forEvent($event->brand_id, $event->event_id) as $id => $name) {
            $categories[] = new CrewSeatCategoryData(id: (string) $id, name: $name);
        }

        return $categories;
    }

    /**
     * One person's row, read the same way as in the matrix.
     */
    public function row(EventSummary $event, CrewMember $member): CrewRowData
    {
        return $this->rows($event, [$member])[0];
    }

    /**
     * @param  list<CrewMember>  $members
     * @return list<CrewRowData>
     */
    private function rows(EventSummary $event, array $members): array
    {
        if ($members === []) {
            return [];
        }

        $ids = array_map(static fn (CrewMember $member): string => $member->id, $members);
        $userIds = array_map(static fn (CrewMember $member): string => $member->user_id, $members);

        $cells = CrewTeamMembership::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('crew_member_id', $ids)
            ->orderBy('created_at')->orderBy('id')
            ->get()
            ->groupBy('crew_member_id');

        $profiles = StafferProfile::query()->whereIn('id', $userIds)->get(['id', 'display_name', 'username'])->keyBy('id');

        $shiftCounts = Assignment::withoutBrandScope()
            ->where('brand_id', $event->brand_id)
            ->whereIn('user_id', $userIds)
            ->whereIn('state', array_map(static fn (AssignmentState $state): string => $state->value, CrewMembership::ACTIVE))
            ->whereIn('shift_id', Shift::withoutBrandScope()->where('brand_id', $event->brand_id)->where('event_id', $event->event_id)->select('id'))
            ->selectRaw('user_id, count(*) as n')
            ->groupBy('user_id')
            ->pluck('n', 'user_id');

        $rows = array_map(static fn (CrewMember $member): CrewRowData => new CrewRowData(
            id: $member->id,
            userId: $member->user_id,
            displayName: $profiles->get($member->user_id)->display_name ?? '',
            username: $profiles->get($member->user_id)?->username,
            addedManually: $member->added_manually,
            shiftCount: (int) ($shiftCounts[$member->user_id] ?? 0),
            cells: array_values(($cells->get($member->id) ?? collect())->map(CrewCellData::fromCell(...))->all()),
            seatResourceTypeId: $member->seat_resource_type_id,
        ), $members);

        usort($rows, static fn (CrewRowData $a, CrewRowData $b): int => [mb_strtolower($a->displayName), $a->id] <=> [mb_strtolower($b->displayName), $b->id]);

        return $rows;
    }
}
