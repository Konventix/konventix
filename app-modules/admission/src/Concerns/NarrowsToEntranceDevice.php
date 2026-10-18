<?php

declare(strict_types=1);

namespace Konventix\Admission\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Doors\EntranceDeviceActor;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * What every device Query narrows by (addendum R6): the device's own brand
 * and the event of its checkpoint, never a parameter — and nothing at all
 * unless the actor is the system actor the entrance API dispatches as
 * (`EntranceDeviceActor::NAME`, `admission:entrance-device`; any other
 * system actor reads nothing either). A
 * device holds no permission, so the Queries declare
 * `Capability::Authenticated`; this is what keeps a signed-in person from
 * reading through them.
 */
trait NarrowsToEntranceDevice
{
    private function isEntranceDevice(Actor $actor): bool
    {
        return $actor->type === ActorType::System && $actor->id === EntranceDeviceActor::NAME;
    }

    /**
     * Narrows a builder to the event of the device's checkpoint, in the
     * device's brand (`checkpoints` is brand-owned; the API host resolves no
     * brand). The event id is resolved once and compared as a plain
     * `where`, so the `(event_id, ...)` indexes serve the hot polling path;
     * a device without a checkpoint matches nothing.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function narrowToDeviceEvent(Builder $query, EntranceDevice $device, string $column = 'event_id'): Builder
    {
        $eventId = Checkpoint::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereKey($device->checkpoint_id)
            ->value('event_id');

        return is_string($eventId)
            ? $query->where($column, $eventId)
            : $query->whereRaw('1 = 0');
    }
}
