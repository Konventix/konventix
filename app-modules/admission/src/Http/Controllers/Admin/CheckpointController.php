<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\SaveCheckpoint;
use Konventix\Admission\Data\CheckpointRowData;
use Konventix\Admission\Data\EntranceTabsData;
use Konventix\Admission\Data\LaneData;
use Konventix\Admission\Data\SaveCheckpointData;
use Konventix\Admission\Data\StationData;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EventStation;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\CheckpointLanesQuery;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the Checkpoints tab of the Einlass page (entrance PWA
 * design §4.3, #328). Dispatcher-only (ADR-0015, addendum §3.3): the event is
 * read through `EntranceSetupEventQuery` (`manage-checkpoints`, 403 without
 * it, then 404 outside the console scope), the doors through
 * `DoorCheckpointsQuery`, the event's stations through `EntranceLookups` (the
 * event row is the authorization, D-ADM-09), and the writes go through
 * `SaveCheckpoint` / `DeleteCheckpoint`; its lanes (D-BDG-13) are
 * `CheckpointLaneController`'s. Only doors are reachable: a URL
 * naming the console checkpoint, or a checkpoint of another event, reads 404
 * and is never confirmed to exist.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CheckpointController
{
    use ResolvesConsoleRows;

    public function index(string $event, ActionDispatcher $dispatcher, EntranceLookups $lookups): Response
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);

        $doors = $dispatcher->query(DoorCheckpointsQuery::class, $summary)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $usage = $lookups->usage($summary, array_values(array_map(
            static fn (Checkpoint $door): string => $door->id,
            $doors->all(),
        )));

        $stations = $lookups->stations($summary);

        $lanes = $dispatcher->query(CheckpointLanesQuery::class, $summary)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $laneUsage = $lookups->laneUsage($summary, array_values(array_map(
            static fn (CheckpointLane $lane): string => $lane->id,
            $lanes->all(),
        )));
        $lanesByDoor = $lanes->groupBy('checkpoint_id');

        return Inertia::render('admin/entrance/Checkpoints', [
            'tabs' => EntranceTabsData::ofEvent($summary, 'checkpoints'),
            'checkpoints' => $doors
                ->map(fn (Checkpoint $door): CheckpointRowData => CheckpointRowData::ofDoor(
                    $door,
                    $usage['devices'][$door->id] ?? 0,
                    $usage['checkIns'][$door->id] ?? 0,
                    $door->station_id === null ? null : $stations->get($door->station_id),
                    array_values(($lanesByDoor[$door->id] ?? collect())->map(fn (CheckpointLane $lane): LaneData => LaneData::ofLane(
                        $lane,
                        $laneUsage['devices'][$lane->id] ?? 0,
                        $laneUsage['stations'][$lane->id] ?? 0,
                    ))->all()),
                ))
                ->all(),
            // What the Station select offers: the plan's stations that are on
            // it now. A door's own station that has left the plan is not an
            // option; its row carries it.
            'stations' => $stations
                ->filter(fn (EventStation $station): bool => $station->isOnPlan())
                ->map(fn (EventStation $station): StationData => StationData::of($station))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, string $event, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $data = SaveCheckpointData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpoint::class, $summary, null, $data->name, $data->handsOverPickups, $data->stationId);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Checkpoint saved.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    public function update(Request $request, string $event, string $checkpoint, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $this->findDoor($dispatcher, $summary, $checkpoint);
        $data = SaveCheckpointData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpoint::class, $summary, $model, $data->name, $data->handsOverPickups, $data->stationId);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Checkpoint saved.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    public function destroy(string $event, string $checkpoint, ActionDispatcher $dispatcher): RedirectResponse
    {
        $summary = $this->resolveEvent($dispatcher, EntranceSetupEventQuery::class, $event);
        $model = $this->findDoor($dispatcher, $summary, $checkpoint);

        $dispatcher->dispatch(DeleteCheckpoint::class, $model);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Checkpoint deleted.')]);

        return to_route('admin.events.entrance.checkpoints', $summary->event_id);
    }

    private function findDoor(ActionDispatcher $dispatcher, EventSummary $summary, string $checkpoint): Checkpoint
    {
        return $dispatcher->query(DoorCheckpointsQuery::class, $summary)
            ->whereKey($checkpoint)
            ->firstOrFail();
    }
}
