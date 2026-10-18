<?php

declare(strict_types=1);

namespace Konventix\Staffing\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Staffing\Concerns\NarrowsToConsoleScope;
use Konventix\Staffing\Enums\Permission;
use Konventix\Staffing\Models\EventSummary;

/**
 * Staffing's read model of Event, narrowed to the given brands (argument
 * `[0]`: list of brand ULIDs). The console resolves the event of its route
 * through here: the brand list *is* the row authorization (ADR-0015
 * "Reads"), an empty list reads nothing. Escapes `BrandScope`: the admin host
 * resolves no brand (ADR-0029).
 *
 * @implements Query<EventSummary>
 */
final class EventSummaryQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewRoster;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $this->withinScope($actor, $arguments[0] ?? []);

        return EventSummary::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
