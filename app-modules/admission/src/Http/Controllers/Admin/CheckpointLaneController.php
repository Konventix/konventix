<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Admission\Actions\DeleteCheckpointLane;
use Konventix\Admission\Actions\SaveCheckpointLane;
use Konventix\Admission\Data\SaveLaneData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Queries\CheckpointLanesQuery;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the lanes of a checkpoint, managed on the Checkpoints tab
 * (#655, D-BDG-13). Dispatcher-only (ADR-0015): the event through
 * `EntranceSetupEventQuery`, the door and lane finders through their Queries
 * (another event's door or lane reads 404), the writes through
 * `SaveCheckpointLane` and `DeleteCheckpointLane`.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CheckpointLaneController
{
    use ResolvesConsoleRows;

    public function store(Request $request, string $event, string $checkpoint, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $dispatcher->query(DoorCheckpointsQuery::class, $summary)->whereKey($checkpoint)->firstOrFail();
        $data = SaveLaneData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpointLane::class, $door, null, $data->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lane saved.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    public function update(Request $request, string $event, string $checkpoint, string $lane, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $dispatcher->query(DoorCheckpointsQuery::class, $summary)->whereKey($checkpoint)->firstOrFail();
        $model = $dispatcher->query(CheckpointLanesQuery::class, $summary)->where('checkpoint_id', $door->id)->whereKey($lane)->firstOrFail();
        $data = SaveLaneData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpointLane::class, $door, $model, $data->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lane saved.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    public function destroy(string $event, string $checkpoint, string $lane, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $dispatcher->query(DoorCheckpointsQuery::class, $summary)->whereKey($checkpoint)->firstOrFail();
        $model = $dispatcher->query(CheckpointLanesQuery::class, $summary)->where('checkpoint_id', $door->id)->whereKey($lane)->firstOrFail();

        $dispatcher->dispatch(DeleteCheckpointLane::class, $model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Lane deleted.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }
}
