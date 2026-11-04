<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\AnnouncesAfterCommit;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\FindsLanes;
use Konventix\Admission\Actions\Concerns\NamesTheActingUser;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\LabelStationPlaced;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Changes where an enrolled label station prints (#655, D-BDG-13): the whole
 * event, all lanes of a door, or one lane. A station on a lane always carries
 * that lane's checkpoint, so a `$checkpointId` sent with a lane must match it.
 * A move is audited (`admission.label-station.placed`, with where it was);
 * saving the same placement again raises nothing.
 */
final class PlaceLabelStation implements AuthorizesRows, AuthorizingAction
{
    use AnnouncesAfterCommit;
    use ChecksConsoleBrand;
    use FindsLanes;
    use NamesTheActingUser;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(EventSummary $event, LabelStation $station, ?string $checkpointId, ?string $laneId): void
    {
        [$checkpointId, $laneId] = $this->resolvePlacement($event->brand_id, $event->event_id, $checkpointId, $laneId);

        $previousCheckpointId = $station->checkpoint_id;
        $previousLaneId = $station->lane_id;

        $station->forceFill(['checkpoint_id' => $checkpointId, 'lane_id' => $laneId])->save();

        if ($previousCheckpointId === $checkpointId && $previousLaneId === $laneId) {
            return;
        }

        $this->announce(new LabelStationPlaced(
            stationId: $station->id,
            eventId: $station->event_id,
            brandId: $station->brand_id,
            actorUserId: $this->actingUserId(),
            label: $station->label,
            checkpointId: $checkpointId,
            laneId: $laneId,
            previousCheckpointId: $previousCheckpointId,
            previousLaneId: $previousLaneId,
        ));
    }
}
