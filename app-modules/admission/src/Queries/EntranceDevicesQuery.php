<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The devices enrolled at a checkpoint of an event (argument `[0]`: its
 * `EventSummary`): the Devices tab's rows and the finder behind a revoke. A
 * device of another event — the same brand's included — never resolves, so
 * the console does not confirm it exists.
 *
 * @implements Query<EntranceDevice>
 */
final class EntranceDevicesQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageCheckpoints;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var EventSummary $event */
        $event = $arguments[0];

        return EntranceDevice::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$event->brand_id]))
            ->whereIn('checkpoint_id', Checkpoint::withoutBrandScope()
                ->where('brand_id', $event->brand_id)
                ->where('event_id', $event->event_id)
                ->select('id'));
    }
}
