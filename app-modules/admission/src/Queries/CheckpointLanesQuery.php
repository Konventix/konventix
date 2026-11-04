<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\CheckpointLane;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The lanes of an event's door checkpoints (argument `[0]`: its
 * `EventSummary`; #655, D-BDG-13): the Checkpoints tab's lane lists, the
 * lane options of the Devices and Label stations tabs, and the finder behind
 * a rename or delete. A lane of another event never resolves.
 *
 * @implements Query<CheckpointLane>
 */
final class CheckpointLanesQuery implements Query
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

        return CheckpointLane::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$event->brand_id]))
            ->whereIn('checkpoint_id', Checkpoint::withoutBrandScope()
                ->doors()
                ->where('brand_id', $event->brand_id)
                ->where('event_id', $event->event_id)
                ->select('id'));
    }
}
