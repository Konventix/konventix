<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin\Concerns;

use Illuminate\Http\Request;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\AttendeeListQuery;
use Konventix\Admission\Support\LabelBatchTargets;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The ticket ids of the attendee list as the print and the label batch read
 * it (#103, #801): the list's search and filters from the request, ordered by
 * name or seat as listed, through `AttendeeListQuery` (so its capability and
 * console scope apply). Needs `HasDataTableQuery` beside it.
 */
trait ResolvesListedTicketIds
{
    /**
     * @return list<string>
     */
    private function listedTicketIds(Request $request, ActionDispatcher $dispatcher, EventSummary $summary): array
    {
        $filters = $this->resolveFilters($request, AttendeeListQuery::FILTERS);
        $search = $request->filled('search') ? $request->string('search')->toString() : null;
        $sort = $this->resolveSort($request, AttendeeListQuery::LIST_SORTS, AttendeeListQuery::SORT_NAME);
        $day = LatestAcceptedCheckIn::day($summary->brand_id, $summary->event_id, now());

        // The query's own order is kept: the batch prints in the list's order.
        $ids = $dispatcher->query(AttendeeListQuery::class, $summary, $search, $filters, $sort, $day)
            ->limit(LabelBatchTargets::LIMIT * 4)->pluck('admissions.id')->all();

        return array_values(array_map(strval(...), $ids));
    }
}
