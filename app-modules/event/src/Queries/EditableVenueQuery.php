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
 * The venue behind its edit page (addendum §3.2, R19), behind
 * `event.manage-venues`, so the edit page keeps answering 403 to a viewer
 * who holds only `event.view-venues`. Argument `[0]`: brand ULIDs (an empty
 * list is the whole console scope).
 *
 * @implements Query<Venue>
 */
final class EditableVenueQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ManageVenues;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $brands = $this->brandsToRead($actor, $brandIds);

        return Venue::withoutBrandScope()
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new Venue)->qualifyColumn('brand_id'), $brands));
    }
}
