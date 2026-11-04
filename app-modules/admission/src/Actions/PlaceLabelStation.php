<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\FindsLanes;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Changes where an enrolled label station prints (#655, D-BDG-13): the whole
 * event, all lanes of a door, or one lane. A station on a lane always carries
 * that lane's checkpoint, so a `$checkpointId` sent with a lane must match it.
 */
final class PlaceLabelStation implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use FindsLanes;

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

        $station->forceFill(['checkpoint_id' => $checkpointId, 'lane_id' => $laneId])->save();
    }
}
