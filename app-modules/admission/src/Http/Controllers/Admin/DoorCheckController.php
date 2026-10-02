<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\SaveEventDoorChecks;
use Konventix\Admission\Data\DoorChecksData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\EventDoorCheckData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console, "Einlass" → Door checks (#328, spec §4.4): the event-wide
 * list every guest is asked about at the door and at the console desk. The
 * capability comes first (403), then the operator scope (404); the list is
 * saved whole, and devices pick it up with their next delta.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class DoorCheckController
{
    use ScopesToOperator;

    public function edit(string $event): Response
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);
        $profile = EntranceEventProfile::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->first();

        return Inertia::render('admin/entrance/DoorChecks', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'door-checks'),
            'event' => ['id' => $summary->event_id, 'name' => $summary->name ?? $summary->event_id],
            'checks' => EventDoorCheckData::ofProfile($profile),
            'limits' => ['max' => EntranceEventProfile::MAX_DOOR_CHECKS, 'labelMax' => EventDoorCheckData::LABEL_MAX],
        ]);
    }

    public function update(Request $request, string $event, SaveEventDoorChecks $save): RedirectResponse
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);
        $data = DoorChecksData::validateAndCreate($request->all());

        $save->handle($summary->brand_id, $summary->event_id, $data->checks);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Door checks saved.')]);

        return back();
    }
}
