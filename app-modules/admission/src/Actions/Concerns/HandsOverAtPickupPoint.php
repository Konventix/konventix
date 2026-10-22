<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions\Concerns;

use BackedEnum;
use Konventix\Admission\Doors\EntranceDeviceActor;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;

/**
 * Who may look up and hand over pickups from the door (ADR-0087 point 6):
 * the entrance API's own system actor, for a device whose checkpoint is a
 * pickup point. There is no user capability at the door (ADR-0033) and none
 * was added (D-COM-31): the right sits on the checkpoint, switched on by
 * whoever manages the checkpoints, and every device enrolled there has it.
 * A device elsewhere is refused by the dispatcher — a 403, audited as a
 * denial like every other.
 *
 * The device (`$arguments[0]`) is the one the bearer token named; the
 * checkpoint is re-read here, in the device's brand, so switching the flag
 * off takes effect on the next request.
 */
trait HandsOverAtPickupPoint
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $device = $arguments[0] ?? null;

        if ($actor->type !== ActorType::System || $actor->id !== EntranceDeviceActor::NAME || ! $device instanceof EntranceDevice) {
            return false;
        }

        return $this->pickupPointOf($device) !== null;
    }

    /** The device's checkpoint when it is a pickup point; null otherwise. */
    private function pickupPointOf(EntranceDevice $device): ?Checkpoint
    {
        $checkpoint = Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($device->checkpoint_id)
            ->first();

        return $checkpoint !== null && $checkpoint->handsOverPickups() ? $checkpoint : null;
    }
}
