<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Konventix\Admission\Data\AttendeeRowData;
use Konventix\Admission\Models\Admission;

/**
 * The attendee list as rows the console dialogs can act on (attendee-list
 * design §4.1, #329), built from the builder `Queries\AttendeeListQuery`
 * returned for the page's actor (ADR-0015 "Reads": the controller runs the
 * Query, this only shapes its rows): one page, and — for the rows that can
 * check in now — the checks the dialog will ask (`OwedChecks`, ADR-0066 plus
 * event-wide) in one read for the whole page. The attendee list and the
 * Einlass Check-in tab both render this, so a ticket found in either opens
 * the same dialog with the same questions.
 */
final class BuildAttendeePage
{
    /**
     * @param  Builder<Admission>  $attendees  as `AttendeeListQuery` returned it, on `$day`
     * @return array{rows: LengthAwarePaginator<int, AttendeeRowData>, outsideEveryDay: bool}
     */
    public function page(Builder $attendees, CheckInDay $day, int $perPage): array
    {
        $page = $attendees->paginate($perPage)->withQueryString();

        $built = collect($this->rows($page->getCollection(), $day))->keyBy('admissionId');

        /** @var LengthAwarePaginator<int, AttendeeRowData> $rows */
        $rows = $page->through(fn (Admission $admission): AttendeeRowData => $built->get($admission->id));

        return ['rows' => $rows, 'outsideEveryDay' => $day->outsideEveryDay];
    }

    /**
     * The list's rows for one page of admissions, with the checks the dialog
     * will ask for those that can check in now, read in one go. The console's
     * page and the token API's list (#684) both come through here.
     *
     * @param  Collection<int, Admission>  $admissions
     * @return list<AttendeeRowData>
     */
    public function rows(Collection $admissions, CheckInDay $day): array
    {
        // Outside every event day the core refuses any check-in, so no row
        // owes a check (the dialog then shows the core's own sentence).
        $owed = $day->outsideEveryDay ? [] : OwedChecks::forMany(
            $admissions->filter(
                fn (Admission $admission): bool => AttendeeRowData::admits($admission->state, $this->lastDirection($admission)),
            )->values(),
            $day->dayId,
        );

        return array_values($admissions->map(
            fn (Admission $admission): AttendeeRowData => AttendeeRowData::ofListRow($admission, $owed[$admission->id] ?? [], $day->outsideEveryDay),
        )->all());
    }

    /**
     * Every row of the filtered, sorted list, for the print view (#103). No
     * owed checks: nobody checks in from paper.
     *
     * @param  Builder<Admission>  $attendees
     * @return array{rows: list<AttendeeRowData>, outsideEveryDay: bool}
     */
    public function all(Builder $attendees, CheckInDay $day): array
    {
        $rows = [];

        foreach ($attendees->get() as $admission) {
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
