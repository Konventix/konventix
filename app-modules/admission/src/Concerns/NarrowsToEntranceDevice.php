<?php

declare(strict_types=1);

namespace Konventix\Admission\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * What every device Query narrows by (addendum R6): the device's own brand
 * and the event of its checkpoint, never a parameter — and nothing at all
 * unless the actor is the system actor the entrance API dispatches as
 * (`EnsureEntranceDevice::ACTOR`, `admission:entrance-device`; any other
 * system actor reads nothing either). A
 * device holds no permission, so the Queries declare
 * `Capability::Authenticated`; this is what keeps a signed-in person from
 * reading through them.
 */
trait NarrowsToEntranceDevice
{
    private function isEntranceDevice(Actor $actor): bool
    {
        return $actor->type === ActorType::System && $actor->id === EnsureEntranceDevice::ACTOR;
    }

    /**
     * The event of the device's checkpoint, as a subquery, in the device's
     * brand (`checkpoints` is brand-owned; the API host resolves no brand).
     *
     * @return Builder<Checkpoint>
     */
    private function eventOfDevice(EntranceDevice $device): Builder
    {
        return Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($device->checkpoint_id)
            ->select('event_id');
    }
}
