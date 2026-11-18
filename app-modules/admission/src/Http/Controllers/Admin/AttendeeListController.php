<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\ExportAttendees;
use Konventix\Admission\Data\AttendeeRowData;
use Konventix\Admission\Data\LabelBatchPlanData;
use Konventix\Admission\Data\LabelStationOptionData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesListedTicketIds;
use Konventix\Admission\Lookups\AttendeeFilterOptions;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Queries\ReprintStationsQuery;
use Konventix\Admission\Support\BuildAttendeePage;
use Konventix\Admission\Support\LabelBatchTargets;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Exports\ExcelCsv;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: the attendee list of one event (attendee-list design
 * §4.1, §4.2, §5, #329). Route middleware already requires the admin host,
 * auth and `platform.access-admin`; here the event is read through
 * `AttendeeEventQuery` (403 without `check-in-attendees`, then 404 for an
 * event outside the console scope or one this module has no summary of) and
 * the rows through `AttendeeListQuery` (ADR-0015, addendum §3.3).
 *
 * The page is shaped by `Support\BuildAttendeePage`: the checks each row owes
 * are read for the whole page in one go, on the event day that covers now —
 * the day a check-in from the dialog would land on.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class AttendeeListController
{
    use HasDataTableQuery;
    use ResolvesConsoleRows;
    use ResolvesListedTicketIds;

    public function index(Request $request, string $event, ActionDispatcher $dispatcher, BuildAttendeePage $build, AttendeeFilterOptions $options): Response
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);

        $perPage = $this->resolvePerPage($request, default: 25);
        $sort = $this->resolveSort($request, AttendeeListQuery::SORTS, AttendeeListQuery::SORT_ACTIVITY);

        // Newest activity first unless the reader chose a direction (§4.1).
        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());
        $page = $build->page($dispatcher->query(AttendeeListQuery::class, $summary, $search, $filters, $sort, $day), $day, $perPage);

        $canPrintBadge = Actor::fromPrincipal($request->user() ?? abort(401))->can(Permission::PrintBadge);

        return Inertia::render('admin/attendees/Index', [
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'attendees' => $page['rows'],
            'filters' => $this->currentFilters($request, $sort, $perPage, $filters),
            // No event day covers now: every check-in state is the last one
            // known, not today's (Task 4 review M2).
            'outsideEventDay' => $page['outsideEveryDay'],
            'ticketTypes' => $options->ticketTypes($summary),
            'seatTypes' => $options->seatTypes($summary),
            // R3: no single admission on this page, so the Action's capability.
            'canPrintBadge' => $canPrintBadge,
            // The event's usable label stations for the row action "Reprint
            // label" (#655): the same choice as on the ticket page.
            'labelStations' => $canPrintBadge
                ? LabelStationOptionData::ofModels($dispatcher->query(ReprintStationsQuery::class, $summary)->orderBy('label')->orderBy('id')->get())
                : [],
            // What the label batch dialog names (#801): read only when it
            // opens, as a partial reload, so the list itself stays as cheap
            // as it was.
            'labelBatch' => Inertia::optional(fn (): ?LabelBatchPlanData => $canPrintBadge ? $this->labelBatchPlan($request, $dispatcher, $summary) : null),
        ]);
    }

    private function labelBatchPlan(Request $request, ActionDispatcher $dispatcher, EventSummary $summary): LabelBatchPlanData
    {
        $ids = $this->listedTicketIds($request, $dispatcher, $summary);
        $targets = new LabelBatchTargets;
        $listed = $targets->select($summary->brand_id, $summary->event_id, $ids, false, LabelBatchTargets::LIMIT + 1)->count();
        $missing = $targets->select($summary->brand_id, $summary->event_id, $ids, true, LabelBatchTargets::LIMIT + 1)->count();

        return new LabelBatchPlanData(
            listed: min($listed, LabelBatchTargets::LIMIT),
            listedLimited: $listed > LabelBatchTargets::LIMIT,
            missing: min($missing, LabelBatchTargets::LIMIT),
            missingLimited: $missing > LabelBatchTargets::LIMIT,
            limit: LabelBatchTargets::LIMIT,
        );
    }

    /**
     * The print view (#103): the list's own search, filters and sort from the
     * query string, every row on one page, by seat or by name. Same Queries
     * as the list.
     */
    public function print(Request $request, string $event, ActionDispatcher $dispatcher, BuildAttendeePage $build): Response
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);

        $sort = $this->resolveSort($request, AttendeeListQuery::LIST_SORTS, AttendeeListQuery::SORT_NAME);
        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());
        $page = $build->all($dispatcher->query(AttendeeListQuery::class, $summary, $search, $filters, $sort, $day), $day);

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
     * streamed in chunks. `ExportAttendees` records the export in the audit
     * trail before the stream starts (addendum R9), because a download that
     * dies halfway still happened.
     */
    public function export(Request $request, string $event, ActionDispatcher $dispatcher): StreamedResponse
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);

        $sort = $this->resolveSort($request, AttendeeListQuery::LIST_SORTS, AttendeeListQuery::SORT_NAME);
        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());
        $builder = $dispatcher->query(AttendeeListQuery::class, $summary, $search, $filters, $sort, $day);

        $dispatcher->dispatch(ExportAttendees::class, $summary, [
            ...$filters,
            'search' => $search,
            'sort' => $sort['column'],
            'dir' => $sort['direction'],
            'rows' => (clone $builder)->reorder()->count(),
        ]);

        return response()->streamDownload(function () use ($builder, $day): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            ExcelCsv::begin($out);
            ExcelCsv::put($out, [
                __('Seat'), __('Name'), __('Username'), __('Ticket type'),
                __('Check-in'), __('Last scan'), __('Ticket'), __('Registration'),
            ]);

            // The sort ends on the admission id, so offset pages never overlap.
            for ($page = 1; ; $page++) {
                $admissions = (clone $builder)->forPage($page, 200)->get();

                foreach ($admissions as $admission) {
                    $row = AttendeeRowData::ofListRow($admission, [], $day->outsideEveryDay);

                    ExcelCsv::put($out, [
                        ExcelCsv::cell($row->seat),
                        ExcelCsv::cell($row->holderUserId === null ? __('Unassigned') : ($row->holderName ?? __('Unnamed holder'))),
                        ExcelCsv::cell($row->holderUsername),
                        ExcelCsv::cell($row->ticketType),
                        match ($row->checkIn->direction) {
                            'in' => __('In'),
                            'out' => __('Out'),
                            default => __('Not yet'),
                        },
                        $row->checkIn->at ?? '',
                        $row->reference,
                        $row->registrationShortId ?? '',
                    ]);
                }

                if ($admissions->count() < 200) {
                    break;
                }
            }

            fclose($out);
        }, 'attendees.csv', ['Content-Type' => 'text/csv']);
    }
}
