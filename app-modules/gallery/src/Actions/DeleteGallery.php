<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;

/**
 * A gallery goes with every image (failed ones included), its files and
 * its interactions.
 */
final class DeleteGallery
{
    public function __construct(private readonly RemoveGalleryImages $remove) {}

    public function handle(Gallery $gallery): void
    {
        $ids = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();

        $this->remove->handle($gallery, array_values($ids));
        $gallery->delete();
    }
}
