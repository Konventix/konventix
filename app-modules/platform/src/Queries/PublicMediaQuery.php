<?php

declare(strict_types=1);

namespace Konventix\Platform\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Models\MediaItem;

/**
 * A media item for the media route, dispatched as `platform:public`; the
 * controller refuses protected items and variants of non-library items as
 * before.
 *
 * @implements Query<MediaItem>
 */
final class PublicMediaQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return MediaItem::withoutBrandScope();
    }
}
