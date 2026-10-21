<?php

declare(strict_types=1);

namespace Konventix\Resources\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Resources\Concerns\NarrowsToConsoleScope;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Enums\StationType;
use Konventix\Resources\Models\Station;

/**
 * The stations of one event (ADR-0086), by name, for the console: the plan
 * viewer's viewpoints and the checks that need to know whether an event has a
 * pickup point. Other modules do not read this; they keep a read model of
 * their own from `StationChanged`.
 *
 * Arguments: `[0]` the list of brand ULIDs (`ConsoleScope::brandIds()`),
 * `[1]` the event ULID, `[2]` an optional `StationType` (or its wire value)
 * to filter by, `[3]` `true` to keep only the stations that are on offer —
 * on a published plan and switched on. Without `[3]` a draft plan's and a
 * deactivated station are listed too, because the console shows what the
 * editor drew. Soft-deleted stations never appear. The brand list is
 * narrowed to the console scope (`NarrowsToConsoleScope`) and the brand
 * scope is lifted on purpose: the console has no brand.
 *
 * @implements Query<Station>
 */
final class EventStationsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewResources;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $requested */
        $requested = $arguments[0] ?? [];
        $brandIds = $this->withinScope($actor, $requested);
        $eventId = (string) ($arguments[1] ?? '');
        $type = $arguments[2] ?? null;
        $availableOnly = ($arguments[3] ?? false) === true;

        $query = Station::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('event_id', $eventId);

        if ($type instanceof StationType) {
            $query->where('type', $type->value);
        } elseif (is_string($type) && $type !== '') {
            $query->where('type', $type);
        }

        if ($availableOnly) {
            $query->available();
        }

        return $query->orderBy('name')->orderBy('id');
    }
}
