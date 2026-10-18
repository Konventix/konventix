<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;

/**
 * The checkpoint a door device is enrolled at, in the device's brand — part
 * of what its bearer token identified (ADR-0033), so a lookup on the
 * authenticated device, not a read for an actor. 404 when it is gone.
 */
final class DeviceCheckpoint
{
    public function of(EntranceDevice $device): Checkpoint
    {
        return Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($device->checkpoint_id)
            ->firstOrFail();
    }
}
