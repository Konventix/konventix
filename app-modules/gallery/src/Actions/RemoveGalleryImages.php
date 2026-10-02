<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Interactions\SubjectPurger;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Removes images of any processing state — a failed or pending image keeps
 * its original file and media row too, so those go with it — together with
 * their reactions, comments and reports.
 */
final class RemoveGalleryImages
{
    public function __construct(private readonly ProtectedMedia $media, private readonly SubjectPurger $purger) {}

    /**
     * @param  list<string>  $imageIds
     */
    public function handle(Gallery $gallery, array $imageIds): int
    {
        $images = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->whereKey($imageIds)->get();

        if ($images->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($images): void {
            $this->purger->purge('gallery', 'image', array_values($images->modelKeys()));
            GalleryImage::withoutBrandScope()->whereKey($images->modelKeys())->delete();
        });

        // Files after the rows: a failed delete leaves an orphan file, never a row without its file.
        foreach ($images as $image) {
            $this->media->delete($image->media_item_id);
        }

        return $images->count();
    }
}
