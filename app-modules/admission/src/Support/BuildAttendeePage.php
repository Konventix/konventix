<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Pagination\LengthAwarePaginator;
use Konventix\Admission\Data\AttendeeRowData;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\AttendeeListQuery;

/**
 * One page of the attendee list as rows the console dialogs can act on
 * (attendee-list design §4.1, #329): the query, the event day it reads on,
 * and — for the rows that can check in now — the checks the dialog will ask
 * (`OwedChecks`, ADR-0066 plus event-wide) in one read for the whole page.
 * The attendee list and the Einlass Check-in tab both render this, so a
 * ticket found in either opens the same dialog with the same questions.
 */
final class BuildAttendeePage
{
    public function __construct(private readonly AttendeeListQuery $query) {}

    /**
     * @param  array<string, string|null>  $filters
     * @param  array{column: string, direction: 'asc'|'desc'}  $sort
     * @return array{rows: LengthAwarePaginator<int, AttendeeRowData>, outsideEveryDay: bool}
     */
    public function handle(EventSummary $summary, ?string $search, array $filters, array $sort, int $perPage): array
    {
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());
        $attendees = $this->query->handle($summary, $search, $filters, $sort, $perPage, $day);

        // Outside every event day the core refuses any check-in, so no row
        // owes a check (the dialog then shows the core's own sentence).
        $owed = $day->outsideEveryDay ? [] : OwedChecks::forMany(
            $attendees->getCollection()->filter(
                fn (Admission $admission): bool => AttendeeRowData::admits($admission->state, $this->lastDirection($admission)),
            )->values(),
            $day->dayId,
        );

        /** @var LengthAwarePaginator<int, AttendeeRowData> $rows */
        $rows = $attendees->through(
            fn (Admission $admission): AttendeeRowData => AttendeeRowData::ofListRow($admission, $owed[$admission->id] ?? [], $day->outsideEveryDay),
        );

        return ['rows' => $rows, 'outsideEveryDay' => $day->outsideEveryDay];
    }

    /**
     * Every row of the filtered, sorted list, for the print view (#103). No
     * owed checks: nobody checks in from paper.
     *
     * @param  array<string, string|null>  $filters
     * @param  array{column: string, direction: 'asc'|'desc'}  $sort
     * @return array{rows: list<AttendeeRowData>, outsideEveryDay: bool}
     */
    public function all(EventSummary $summary, ?string $search, array $filters, array $sort): array
    {
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());
        $rows = [];

        foreach ($this->query->builder($summary, $search, $filters, $sort, $day)->get() as $admission) {
            $rows[] = AttendeeRowData::ofListRow($admission, [], $day->outsideEveryDay);
        }

        return ['rows' => $rows, 'outsideEveryDay' => $day->outsideEveryDay];
    }

    private function lastDirection(Admission $admission): ?string
    {
        $direction = $admission->getAttribute('last_direction');

        return is_string($direction) ? $direction : null;
    }
}
