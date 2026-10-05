<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The images of the given brands' galleries (argument `[0]`: list of brand
 * ULIDs, as `GalleriesQuery`) in every processing state — the console shows
 * pending and failed ones too. The caller narrows to one gallery
 * (`->where('gallery_id', …)`), orders them and finds one by id, so an image
 * of another gallery is unknown, never a leak.
 *
 * @implements Query<GalleryImage>
 */
final class GalleryImagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];

        return GalleryImage::withoutBrandScope()->whereIn('brand_id', $brandIds);
    }
}
