<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\CheckpointRowData;
use Konventix\Admission\Data\LaneData;
use Konventix\Admission\Lookups\EntranceLookups;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Queries\CheckpointLanesQuery;
use Konventix\Admission\Queries\DoorCheckpointsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * An event's doors with their lanes, usage and station, as the console's
 * Checkpoints tab and the token API show them (#684). The doors and lanes are
 * read through their Queries for the caller's actor; the event row the caller
 * passes is the authorization (D-ADM-09).
 */
final class BuildCheckpointRows
{
    public function __construct(private readonly EntranceLookups $lookups) {}

    /**
     * @return list<CheckpointRowData>
     */
    public function for(ActionDispatcher $dispatcher, EventSummary $summary): array
    {
        $doors = $dispatcher->query(DoorCheckpointsQuery::class, $summary)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $usage = $this->lookups->usage($summary, array_values(array_map(
            static fn (Checkpoint $door): string => $door->id,
            $doors->all(),
        )));

        $stations = $this->lookups->stations($summary);

        $lanes = $dispatcher->query(CheckpointLanesQuery::class, $summary)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
        $laneUsage = $this->lookups->laneUsage($summary, array_values(array_map(
            static fn (CheckpointLane $lane): string => $lane->id,
            $lanes->all(),
        )));
        $lanesByDoor = $lanes->groupBy('checkpoint_id');

        return array_values($doors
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
            ->all());
    }
}
