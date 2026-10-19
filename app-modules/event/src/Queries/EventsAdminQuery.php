<?php

declare(strict_types=1);

namespace Konventix\Event\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Concerns\NarrowsToConsoleScope;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The operator console's view of events (addendum §3.2, R19), behind
 * `event.view-events`: the list, the dashboard page and the finder of every
 * write endpoint of an event. Not the token API's `EventsQuery`, which reads
 * through the ambient brand the API host fixes; the admin host has none
 * (ADR-0029), hence `withoutBrandScope()` plus the console scope.
 *
 * Arguments: `[0]` brand ULIDs (an empty list is the whole console scope,
 * narrowed to it either way), `[1]` the search term over name and slug.
 *
 * @implements Query<Event>
 */
final class EventsAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewEvents;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $search = $arguments[1] ?? null;
        $brands = $this->brandsToRead($actor, $brandIds);

        return Event::withoutBrandScope()
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new Event)->qualifyColumn('brand_id'), $brands))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';

                $query->where(function (Builder $inner) use ($term): void {
                    $inner->where((new Event)->qualifyColumn('name'), 'ilike', $term)
                        ->orWhere((new Event)->qualifyColumn('slug'), 'ilike', $term);
                });
            });
    }
}
