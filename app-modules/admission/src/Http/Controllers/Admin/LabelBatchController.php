<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Admission\Actions\RequestLabelBatch;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesListedTicketIds;
use Konventix\Admission\Queries\AttendeeEventQuery;
use Konventix\Admission\Queries\ReprintStationsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The label batch of the attendee list (#801): the labels of what the list
 * shows, or only those still missing, queued at one of the event's label
 * stations in the list's order. The event through `AttendeeEventQuery`
 * (`check-in-attendees`, 404 outside the scope), the station through
 * `ReprintStationsQuery` (`print-badge`, 404 for another event's), the jobs by
 * `RequestLabelBatch`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class LabelBatchController
{
    use HasDataTableQuery;
    use ResolvesConsoleRows;
    use ResolvesListedTicketIds;

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, AttendeeEventQuery::class, $event);
        $validated = $request->validate([
            'stationId' => ['required', 'string', 'max:26'],
            'scope' => ['required', 'in:pending,listed'],
        ]);

        $station = $dispatcher->query(ReprintStationsQuery::class, $summary)->whereKey($validated['stationId'])->firstOrFail();

        /** @var array{count: int, limited: bool} $result */
        $result = $dispatcher->dispatch(
            RequestLabelBatch::class,
            $summary,
            $station,
            $this->listedTicketIds($request, $dispatcher, $summary),
            $validated['scope'] === 'pending',
            (string) ($request->user() ?? abort(401))->getAuthIdentifier(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice(
            '{1} :count label sent to :station.|[2,*] :count labels sent to :station.',
            $result['count'],
            ['count' => $result['count'], 'station' => $station->label],
        )]);

        return back(fallback: route('admin.events.attendees.index', $summary->event_id));
    }
}
