<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;

/**
 * Finds a lane the way the console may name one (#655, D-BDG-13): a lane of a
 * door checkpoint of this brand and event. Another event's lane reads exactly
 * like an unknown id.
 */
trait FindsLanes
{
    /**
     * @throws ValidationException
     */
    private function laneOfEvent(string $brandId, string $eventId, string $laneId, string $field = 'laneId'): CheckpointLane
    {
        return CheckpointLane::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('checkpoint_id', Checkpoint::withoutBrandScope()
                ->doors()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->select('id'))
            ->whereKey($laneId)
            ->first()
            ?? throw ValidationException::withMessages([
                $field => __('Choose a lane of this event.'),
            ]);
    }

    /**
     * Validates where a label station is placed and returns
     * `[checkpointId, laneId]`, the checkpoint filled in from the lane.
     *
     * @return array{0: string|null, 1: string|null}
     *
     * @throws ValidationException
     */
    private function resolvePlacement(string $brandId, string $eventId, ?string $checkpointId, ?string $laneId): array
    {
        if ($laneId !== null) {
            $lane = $this->laneOfEvent($brandId, $eventId, $laneId);

            if ($checkpointId !== null && $checkpointId !== $lane->checkpoint_id) {
                throw ValidationException::withMessages([
                    'laneId' => __('The lane does not belong to that checkpoint.'),
                ]);
            }

            return [$lane->checkpoint_id, $lane->id];
        }

        if ($checkpointId !== null) {
            $exists = Checkpoint::withoutBrandScope()
                ->doors()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->whereKey($checkpointId)
                ->exists();

            if (! $exists) {
                throw ValidationException::withMessages([
                    'checkpointId' => __('Choose a door checkpoint of this event.'),
                ]);
            }
        }

        return [$checkpointId, null];
    }
}
