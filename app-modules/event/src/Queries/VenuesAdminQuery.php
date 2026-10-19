<?php

declare(strict_types=1);

namespace Konventix\Event\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Event\Concerns\NarrowsToConsoleScope;
use Konventix\Event\Enums\Permission;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The operator console's view of venues (addendum §3.2, R19), behind
 * `event.view-venues`: the venue list, the finder of the venue update and
 * the finder of the venue half of an assignment. The navigation entry
 * "Venues" names this Query.
 *
 * Arguments: `[0]` brand ULIDs (an empty list is the whole console scope),
 * `[1]` the search term over name and city.
 *
 * @implements Query<Venue>
 */
final class VenuesAdminQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewVenues;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $search = $arguments[1] ?? null;
        $brands = $this->brandsToRead($actor, $brandIds);

        return Venue::withoutBrandScope()
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new Venue)->qualifyColumn('brand_id'), $brands))
            ->when(is_string($search) && $search !== '', function (Builder $query) use ($search): void {
                $term = '%'.$search.'%';

                $query->where(function (Builder $inner) use ($term): void {
                    $inner->where((new Venue)->qualifyColumn('name'), 'ilike', $term)
                        ->orWhere((new Venue)->qualifyColumn('city'), 'ilike', $term);
                });
            });
    }
}
