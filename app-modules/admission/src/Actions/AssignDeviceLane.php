<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Puts a scanner on a lane of its checkpoint, or back on the checkpoint as a
 * whole with null (#655, D-BDG-13). The lane must belong to the device's own
 * checkpoint; a lane of another checkpoint or event reads like an unknown id.
 */
final class AssignDeviceLane implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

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
    public function handle(EntranceDevice $device, ?string $laneId): void
    {
        if ($laneId !== null) {
            $found = CheckpointLane::withoutBrandScope()
                ->where('brand_id', $device->brand_id)
                ->where('checkpoint_id', $device->checkpoint_id)
                ->whereKey($laneId)
                ->exists();

            if (! $found) {
                throw ValidationException::withMessages([
                    'laneId' => __('Choose a lane of this device’s checkpoint.'),
                ]);
            }
        }

        $device->forceFill(['lane_id' => $laneId])->save();
    }
}
