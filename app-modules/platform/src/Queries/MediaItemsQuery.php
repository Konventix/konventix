<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Concerns\NarrowsToConsoleScope;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Models\MediaItem;

/**
 * The media library list and the finder of deletes: library items only
 * (protected and public variants live elsewhere). `[0]` brand ids (`[]` =
 * the whole console scope), `[1]` the search (file name).
 *
 * @implements Query<MediaItem>
 */
final class MediaItemsQuery implements Query
{
    use NarrowsToConsoleScope;

    public static function capability(): BackedEnum
    {
        return Permission::ViewMedia;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $brands = $this->brandsToRead($actor, $arguments[0] ?? []);
        $search = $arguments[1] ?? null;

        return MediaItem::withoutBrandScope()
            ->where('access', MediaAccess::Library->value)
            ->when($brands !== null, fn (Builder $query) => $query->whereIn((new MediaItem)->qualifyColumn('brand_id'), $brands))
            ->when(is_string($search) && $search !== '', fn (Builder $query) => $query->where('original_filename', 'ilike', '%'.$search.'%'));
    }
}
