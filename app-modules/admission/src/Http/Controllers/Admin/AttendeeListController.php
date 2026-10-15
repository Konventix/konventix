<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Data\AttendeeRowData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Queries\AttendeeFilterOptions;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Support\BuildAttendeePage;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: the attendee list of one event (attendee-list design
 * §4.1, §4.2, §5, #329). Route middleware already requires the admin host,
 * auth and `platform.access-admin`; here the capability comes first (403
 * without it), then the operator scope (404 for another operator's event, or
 * an event this module has no summary of).
 *
 * The page is built by `Support\BuildAttendeePage`: the checks each row owes
 * are read for the whole page in one go, on the event day that covers now —
 * the day a check-in from the dialog would land on.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class AttendeeListController
{
    use HasDataTableQuery;
    use ScopesToOperator;

    public function index(Request $request, string $event, BuildAttendeePage $build, AttendeeFilterOptions $options): Response
    {
        Gate::authorize(Permission::CheckInAttendees->value);

        $summary = $this->findEventSummary($event);

        $perPage = $this->resolvePerPage($request, default: 25);
        $sort = $this->resolveSort($request, AttendeeListQuery::SORTS, AttendeeListQuery::SORT_ACTIVITY);

        // Newest activity first unless the reader chose a direction (§4.1).
        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $page = $build->handle($summary, $search, $filters, $sort, $perPage);

        return Inertia::render('admin/attendees/Index', [
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'attendees' => $page['rows'],
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
            // No event day covers now: every check-in state is the last one
            // known, not today's (Task 4 review M2).
            'outsideEventDay' => $page['outsideEveryDay'],
            'ticketTypes' => $options->ticketTypes($summary),
            'seatTypes' => $options->seatTypes($summary),
            'canPrintBadge' => Gate::allows(Permission::PrintBadge->value),
        ]);
    }

    /**
     * The print view (#103): the list's own search, filters and sort from the
     * query string, every row on one page, by seat or by name. Same gate and
     * operator scope as the list.
     */
    public function print(Request $request, string $event, BuildAttendeePage $build): Response
    {
        Gate::authorize(Permission::CheckInAttendees->value);

        $summary = $this->findEventSummary($event);

        $sort = $this->resolveSort($request, AttendeeListQuery::LIST_SORTS, AttendeeListQuery::SORT_NAME);
        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $page = $build->all($summary, $search, $filters, $sort);

        return Inertia::render('admin/attendees/Print', [
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'rows' => $page['rows'],
            'sort' => $sort['column'],
            'dir' => $sort['direction'],
            'filters' => ['search' => $search, ...$filters],
            'outsideEventDay' => $page['outsideEveryDay'],
        ]);
    }

    /**
     * The CSV export (#103): the list's search, filters and sort, every row,
     * streamed in chunks. Pulling every guest's name out of the system
     * changes nothing, so there is no domain event for the audit trail to
     * hear: the export records itself, before the stream starts, because a
     * download that dies halfway still happened.
     */
    public function export(Request $request, string $event, AttendeeListQuery $query, AuditRecorder $auditRecorder): StreamedResponse
    {
        Gate::authorize(Permission::CheckInAttendees->value);

        $summary = $this->findEventSummary($event);

        $sort = $this->resolveSort($request, AttendeeListQuery::LIST_SORTS, AttendeeListQuery::SORT_NAME);
        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());
        $builder = $query->builder($summary, $search, $filters, $sort, $day);

        $auditRecorder->record(
            action: 'admission.attendees.exported',
            subjectId: $summary->event_id,
            brandId: $summary->brand_id,
            context: [
                ...$filters,
                'search' => $search,
                'sort' => $sort['column'],
                'dir' => $sort['direction'],
                'rows' => (clone $builder)->reorder()->count(),
            ],
        );

        return response()->streamDownload(function () use ($builder, $day): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, [
                __('Seat'), __('Name'), __('Username'), __('Ticket type'),
                __('Check-in'), __('Last scan'), __('Ticket'), __('Registration'),
            ], escape: '\\');

            // The sort ends on the admission id, so offset pages never overlap.
            for ($page = 1; ; $page++) {
                $admissions = (clone $builder)->forPage($page, 200)->get();

                foreach ($admissions as $admission) {
                    $row = AttendeeRowData::ofListRow($admission, [], $day->outsideEveryDay);

                    fputcsv($out, [
                        self::cell($row->seat),
                        self::cell($row->holderUserId === null ? __('Unassigned') : ($row->holderName ?? __('Unnamed holder'))),
                        self::cell($row->holderUsername),
                        self::cell($row->ticketType),
                        match ($row->checkIn->direction) {
                            'in' => __('In'),
                            'out' => __('Out'),
                            default => __('Not yet'),
                        },
                        $row->checkIn->at ?? '',
                        $row->reference,
                        $row->registrationShortId ?? '',
                    ], escape: '\\');
                }

                if ($admissions->count() < 200) {
                    break;
                }
            }

            fclose($out);
        }, 'attendees.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * A text a guest typed (a display name) must not run as a formula when
     * the sheet is opened: a leading `=`, `+`, `-`, `@`, tab or carriage
     * return gets a quote in front.
     */
    private static function cell(?string $value): string
    {
        $value ??= '';

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
