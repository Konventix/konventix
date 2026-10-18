<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\SaveEventDoorChecks;
use Konventix\Admission\Data\DoorChecksData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console, "Einlass" → Door checks (#328, spec §4.4): the event-wide
 * list every guest is asked about at the door and at the console desk. The
 * event through `EntranceSetupEventQuery` (403 without `manage-checkpoints`,
 * then 404 outside the console scope); the list is saved whole by
 * `SaveEventDoorChecks`, and devices pick it up with their next delta.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class DoorCheckController
{
    use ResolvesConsoleRows;

    public function edit(string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups): Response
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);

        return Inertia::render('admin/entrance/DoorChecks', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'door-checks'),
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'checks' => EventDoorCheckData::ofProfile($lookups->profile($summary)),
            'limits' => ['max' => EventDoorCheckData::MAX_CHECKS, 'labelMax' => EventDoorCheckData::LABEL_MAX],
        ]);
    }

    public function update(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $data = DoorChecksData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveEventDoorChecks::class, $summary, $data->checks);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Door checks saved.')]);

        return back();
    }
}
