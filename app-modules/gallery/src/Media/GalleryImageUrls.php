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

    /**
     * `for()` for a page of images of one gallery, keyed by image id.
     *
     * @param  iterable<GalleryImage>  $images
     * @return array<string, string>
     */
    public static function forMany(Gallery $gallery, iterable $images, string $variant): array
    {
        $pairs = [];

        foreach ($images as $image) {
            $pairs[] = [$gallery, $image];
        }

        return self::forPairs($pairs, $variant);
    }

    /**
     * `for()` for images of several galleries (an index's covers) with one
     * media lookup instead of one per image; keyed by image id.
     *
     * @param  list<array{0: Gallery, 1: GalleryImage}>  $pairs
     * @return array<string, string>
     */
    public static function forPairs(array $pairs, string $variant): array
    {
        $publicIds = [];

        foreach ($pairs as [$gallery, $image]) {
            if ($gallery->isServedPublicly()) {
                $publicIds[] = $image->media_item_id;
            }
        }

        $public = $publicIds === [] ? [] : app(ProtectedMedia::class)->publicUrls(array_values(array_unique($publicIds)), $variant);
        $urls = [];

        foreach ($pairs as [$gallery, $image]) {
            $urls[$image->id] = ($gallery->isServedPublicly() ? ($public[$image->media_item_id] ?? null) : null)
                ?? route('gallery.media', ['image' => $image->id, 'variant' => $variant]);
        }

        return $urls;
    }

    public static function preview(GalleryImage $image, string $variant): string
    {
        return route('admin.galleries.images.preview', ['image' => $image->id, 'variant' => $variant]);
    }
}
