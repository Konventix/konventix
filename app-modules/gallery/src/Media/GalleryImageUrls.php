<?php

declare(strict_types=1);

namespace Konventix\Gallery\Media;

use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Where a viewer's browser fetches an image: the library's public URL while
 * the gallery is served publicly, otherwise the gallery route, which checks
 * the viewer on every request (D-GAL-06).
 */
final class GalleryImageUrls
{
    public static function for(Gallery $gallery, GalleryImage $image, string $variant): string
    {
        return ($gallery->isServedPublicly() ? app(ProtectedMedia::class)->publicUrl($image->media_item_id, $variant) : null)
            ?? route('gallery.media', ['image' => $image->id, 'variant' => $variant]);
    }

    public static function preview(GalleryImage $image, string $variant): string
    {
        return route('admin.galleries.images.preview', ['image' => $image->id, 'variant' => $variant]);
    }
}
