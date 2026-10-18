<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToEntranceDevice;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The tickets a door device may check in by id after a name search (entrance
 * PWA design §5.6): its own brand and its checkpoint's event (argument `[0]`:
 * the `EntranceDevice`); the caller pins the id, and an unknown, foreign or
 * other-event ticket answers 404. `CheckInFromDevice` repeats the event check
 * under its lock. For the entrance-device actor only.
 *
 * @implements Query<Admission>
 */
final class EntranceAdmissionQuery implements Query
{
    use NarrowsToEntranceDevice;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EntranceDevice $device */
        $device = $arguments[0];

        if (! $this->isEntranceDevice($actor)) {
            return Admission::withoutBrandScope()->whereRaw('1 = 0');
        }

        return Admission::withoutBrandScope()
            ->where('brand_id', $device->brand_id)
            ->whereIn('event_id', $this->eventOfDevice($device));
    }
}
