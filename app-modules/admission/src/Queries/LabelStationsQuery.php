<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The label stations of an event (argument `[0]`: its `EventSummary`): the
 * Label stations tab's rows and the finder behind revoke and "Print test
 * label". A station of another event never resolves (#655).
 *
 * @implements Query<LabelStation>
 */
final class LabelStationsQuery implements Query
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

        return LabelStation::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$event->brand_id]))
            ->where('event_id', $event->event_id);
    }
}
