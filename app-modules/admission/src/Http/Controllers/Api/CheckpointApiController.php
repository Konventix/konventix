<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Admission\Actions\DeleteCheckpoint;
use Konventix\Admission\Actions\DeleteCheckpointLane;
use Konventix\Admission\Actions\SaveCheckpoint;
use Konventix\Admission\Actions\SaveCheckpointLane;
use Konventix\Admission\Data\AdmissionCheckpointsData;
use Konventix\Admission\Data\CheckpointRowData;
use Konventix\Admission\Data\SaveCheckpointData;
use Konventix\Admission\Data\SaveLaneData;
use Konventix\Admission\Http\Controllers\Api\Concerns\ResolvesAdmissionRows;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\EntranceSetupEventQuery;
use Konventix\Admission\Support\BuildCheckpointRows;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;

/**
 * An event's door checkpoints and their lanes through the token API (#684):
 * the console's Checkpoints tab (`Admin\CheckpointController`,
 * `Admin\CheckpointLaneController`) over the same finder Queries and Actions,
 * all under `admission.manage-checkpoints`. A controller here only
 * dispatches. Only doors are reachable; the console checkpoint and another
 * event's door read 404.
 *
 * What the live door sees is what the console's edit shows it: the devices
 * pick a changed door or lane up with their next delta. Nothing here pairs a
 * device, scans a ticket or mints a door credential.
 */
final class CheckpointApiController
{
    use ResolvesAdmissionRows;

    #[Endpoint(summary: 'List the door checkpoints of an event with their lanes, usage and station')]
    #[Returns(data: AdmissionCheckpointsData::class)]
    public function index(Request $request, string $event, ActionDispatcher $dispatcher, BuildCheckpointRows $rows): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);

        return response()->json(['data' => (new AdmissionCheckpointsData($rows->for($dispatcher, $summary)))->toArray()]);
    }

    #[Endpoint(summary: 'Add a door checkpoint to an event', errors: ['validation_failed'], request: SaveCheckpointData::class)]
    #[Returns(data: CheckpointRowData::class, status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher, BuildCheckpointRows $rows): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);
        $data = SaveCheckpointData::validateAndCreate($request->all());

        /** @var Checkpoint $door */
        $door = $dispatcher->dispatch(SaveCheckpoint::class, $summary, null, $data->name, $data->handsOverPickups, $data->stationId);

        return response()->json(['data' => $this->row($rows, $dispatcher, $summary, $door->id)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a door\'s name, pickup switch and station; a station left out clears it', errors: ['validation_failed'], request: SaveCheckpointData::class)]
    #[Returns(data: CheckpointRowData::class)]
    public function update(Request $request, string $event, string $checkpoint, ActionDispatcher $dispatcher, BuildCheckpointRows $rows): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $this->door($dispatcher, $summary, $checkpoint);
        $data = SaveCheckpointData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpoint::class, $summary, $door, $data->name, $data->handsOverPickups, $data->stationId);

        return response()->json(['data' => $this->row($rows, $dispatcher, $summary, $door->id)->toArray()]);
    }

    #[Endpoint(summary: 'Delete a door that has no devices, check-ins or label stations', errors: ['validation_failed'], noContent: true)]
    public function destroy(Request $request, string $event, string $checkpoint, ActionDispatcher $dispatcher): Response
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);

        $dispatcher->dispatch(DeleteCheckpoint::class, $this->door($dispatcher, $summary, $checkpoint));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Add a lane to a door; answers the door with its lanes', errors: ['validation_failed'], request: SaveLaneData::class)]
    #[Returns(data: CheckpointRowData::class, status: 201)]
    public function storeLane(Request $request, string $event, string $checkpoint, ActionDispatcher $dispatcher, BuildCheckpointRows $rows): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $this->door($dispatcher, $summary, $checkpoint);
        $data = SaveLaneData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpointLane::class, $door, null, $data->name);

        return response()->json(['data' => $this->row($rows, $dispatcher, $summary, $door->id)->toArray()], 201);
    }

    #[Endpoint(summary: 'Rename a lane; answers the door with its lanes', errors: ['validation_failed'], request: SaveLaneData::class)]
    #[Returns(data: CheckpointRowData::class)]
    public function updateLane(Request $request, string $event, string $checkpoint, string $lane, ActionDispatcher $dispatcher, BuildCheckpointRows $rows): JsonResponse
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $this->door($dispatcher, $summary, $checkpoint);
        $model = $this->lane($dispatcher, $summary, $door, $lane);
        $data = SaveLaneData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveCheckpointLane::class, $door, $model, $data->name);

        return response()->json(['data' => $this->row($rows, $dispatcher, $summary, $door->id)->toArray()]);
    }

    #[Endpoint(summary: 'Delete a lane; its scanners and label stations fall back to the whole door', noContent: true)]
    public function destroyLane(Request $request, string $event, string $checkpoint, string $lane, ActionDispatcher $dispatcher): Response
    {
        $summary = $this->event($request, $dispatcher, EntranceSetupEventQuery::class, $event);
        $door = $this->door($dispatcher, $summary, $checkpoint);

        $dispatcher->dispatch(DeleteCheckpointLane::class, $this->lane($dispatcher, $summary, $door, $lane));

        return response()->noContent();
    }

    private function row(BuildCheckpointRows $rows, ActionDispatcher $dispatcher, EventSummary $summary, string $doorId): CheckpointRowData
    {
        foreach ($rows->for($dispatcher, $summary) as $row) {
            if ($row->id === $doorId) {
                return $row;
            }
        }

        abort(404);
    }
}
