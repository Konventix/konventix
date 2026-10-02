<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;

/**
 * The organiser's order: `m…` sort keys sort before the capture-time ones,
 * so the listed images lead in the given order.
 */
final class ReorderGalleryImages
{
    /**
     * @param  list<string>  $orderedIds
     */
    public function handle(Gallery $gallery, array $orderedIds): void
    {
        $known = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->whereKey($orderedIds)->count();

        if ($known !== count(array_unique($orderedIds))) {
            throw GalleryRefused::unknownImage();
        }

        DB::transaction(function () use ($gallery, $orderedIds): void {
            foreach ($orderedIds as $index => $id) {
                GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->whereKey($id)->update(['sort_key' => GalleryImage::manualSortKey($index)]);
            }
        });
    }
}
