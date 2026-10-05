<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Access\VisibleGalleries;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The ready images of the galleries a reader may see (spec D3: the protected-
 * media read of `GalleryMediaController`, and the expanded image of the
 * gallery page). The audience rule is `ViewableGalleriesQuery`'s, applied as a
 * subquery, so an image is exactly as visible as its gallery; an image that
 * is still pending or failed is never served. Under the ambient `BrandScope`:
 * another brand's image on this host is simply absent.
 *
 * @implements Query<GalleryImage>
 */
final class ViewableImagesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $galleries = app(VisibleGalleries::class)->query($actor->type === ActorType::User ? $actor->id : null);

        return GalleryImage::query()
            ->where('processing_state', ImageProcessingState::Ready)
            ->whereIn('gallery_id', $galleries->select('id'));
    }
}
