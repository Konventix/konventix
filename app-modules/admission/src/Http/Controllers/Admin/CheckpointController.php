<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\SaveCheckpoint;
use Konventix\Admission\Data\CheckpointRowData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\SaveCheckpointData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the Checkpoints tab of the Einlass page (entrance PWA
 * design §4.3, #328). Capability first (403), then the event's scope (404).
 * Only doors are reachable: a URL naming the console checkpoint, or a
 * checkpoint of another event, reads 404 and is never confirmed to exist.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CheckpointController
{
    use ScopesToOperator;

    public function index(string $event): Response
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);

        $doors = Checkpoint::withoutBrandScope()
            ->doors()
            ->where('brand_id', $summary->brand_id)
            ->where('event_id', $summary->event_id)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $ids = $doors->pluck('id')->all();

        $deviceCounts = EntranceDevice::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->whereIn('checkpoint_id', $ids)
            ->selectRaw('checkpoint_id, count(*) as n')
            ->groupBy('checkpoint_id')
            ->pluck('n', 'checkpoint_id');

        $checkInCounts = CheckIn::withoutBrandScope()
            ->where('brand_id', $summary->brand_id)
            ->whereIn('checkpoint_id', $ids)
            ->selectRaw('checkpoint_id, count(*) as n')
            ->groupBy('checkpoint_id')
            ->pluck('n', 'checkpoint_id');

        return Inertia::render('admin/entrance/Checkpoints', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'checkpoints'),
            'checkpoints' => $doors
                ->map(fn (Checkpoint $door): CheckpointRowData => new CheckpointRowData(
                    id: $door->id,
                    name: $door->name,
                    deviceCount: (int) ($deviceCounts[$door->id] ?? 0),
                    checkInCount: (int) ($checkInCounts[$door->id] ?? 0),
                    deletable: ($deviceCounts[$door->id] ?? 0) === 0 && ($checkInCounts[$door->id] ?? 0) === 0,
                ))
                ->all(),
        ]);
    }

    public function store(Request $request, string $event, SaveCheckpoint $save): RedirectResponse
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);
        $data = SaveCheckpointData::validateAndCreate($request->all());

        $save->handle($summary->brand_id, $summary->event_id, null, $data->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Checkpoint saved.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    public function update(Request $request, string $event, string $checkpoint, SaveCheckpoint $save): RedirectResponse
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findDoor($summary->brand_id, $summary->event_id, $checkpoint);
        $data = SaveCheckpointData::validateAndCreate($request->all());

        $save->handle($summary->brand_id, $summary->event_id, $model, $data->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Checkpoint saved.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    public function destroy(string $event, string $checkpoint, DeleteCheckpoint $delete): RedirectResponse
    {
        Gate::authorize(Permission::ManageCheckpoints->value);

        $summary = $this->findEventSummary($event);
        $model = $this->findDoor($summary->brand_id, $summary->event_id, $checkpoint);

        $delete->handle($model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Checkpoint deleted.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    private function findDoor(string $brandId, string $eventId, string $checkpoint): Checkpoint
    {
        return Checkpoint::withoutBrandScope()
            ->doors()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereKey($checkpoint)
            ->firstOrFail();
    }
}
