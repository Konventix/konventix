<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Admission\Actions\RequestLabelReprint;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Queries\BadgeAdmissionQuery;
use Konventix\Admission\Queries\ReprintStationsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The console's label reprint (#655): choose one of the event's label
 * stations on the ticket page and a `reprint` job is queued for it. The
 * ticket through `BadgeAdmissionQuery` (`print-badge`, 403 then 404 outside
 * the scope), the station through `ReprintStationsQuery` (404 for another
 * event's). The ledger line is written when the station acknowledges.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class LabelReprintController
{
    use ResolvesConsoleRows;

    public function store(Request $request, string $admission, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate(['stationId' => ['required', 'string', 'max:26']]);
        $model = $this->resolveAdmission($dispatcher, BadgeAdmissionQuery::class, $admission);
        $station = $dispatcher->query(ReprintStationsQuery::class, $model)->whereKey($validated['stationId'])->firstOrFail();

        $dispatcher->dispatch(RequestLabelReprint::class, $model, $station, (string) ($request->user() ?? abort(401))->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Label sent to :station.', ['station' => $station->label])]);

        // Back to where the operator asked: the ticket page, or a row of the attendee list.
        return back(fallback: route('admin.tickets.show', $model->id));
    }
}
