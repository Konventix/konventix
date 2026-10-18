<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The doors of an event (argument `[0]`: its `EventSummary`, already found by
 * the tab's event Query): the Checkpoints tab's rows, the Devices tab's door
 * options and the finder behind a rename or delete. Only doors — the console
 * checkpoint is never listed, renamed or offered (#328), so a URL naming it
 * reads 404. The event's brand is held to the console scope again: a Query is
 * the only line of defence of a read.
 *
 * @implements Query<Checkpoint>
 */
final class DoorCheckpointsQuery implements Query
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

        return Checkpoint::withoutBrandScope()
            ->doors()
            ->whereIn('brand_id', $this->withinScope($actor, [$event->brand_id]))
            ->where('event_id', $event->event_id);
    }
}
