<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Concerns\NarrowsToConsoleScope;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The usable label stations of an admission's event (argument `[0]`: the
 * `Admission`, or the event's `EventSummary` for the attendee list, which
 * shows one choice for all its rows): what the reprint button offers and what
 * its finder accepts. `print-badge`, like the PDF badge (#655).
 *
 * @implements Query<LabelStation>
 */
final class ReprintStationsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::PrintBadge;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var Admission|EventSummary $admission */
        $admission = $arguments[0];

        return LabelStation::withoutBrandScope()
            ->whereIn('brand_id', $this->withinScope($actor, [$admission->brand_id]))
            ->where('event_id', $admission->event_id)
            ->whereNull('revoked_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
