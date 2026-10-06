<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission as PlatformPermission;

/**
 * The console preview for a person who may moderate but not manage galleries
 * (`GalleryImagePreviewController` tries `GalleryImagesQuery` first and falls
 * back here): same rows, Platform's capability. A moderator sees a draft's
 * image, which is the point, but never the original (the controller asks for
 * the manage capability there).
 *
 * @implements Query<GalleryImage>
 */
final class ModeratedGalleryImagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return PlatformPermission::ModerateInteractions;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(GalleryImagesQuery::class)->for($actor, ...$arguments);
    }
}
