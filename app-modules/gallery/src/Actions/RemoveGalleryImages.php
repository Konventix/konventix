<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Jobs\DeleteGalleryMedia;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Interactions\SubjectPurger;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Removes images of any processing state — a failed or pending image keeps
 * its original file and media row too, so those go with it — together with
 * their reactions, comments and reports.
 *
 * The image rows and interactions go in one transaction, which also
 * restricts the media so the library stops serving it at once. The files
 * and media rows follow in queued slices (`DeleteGalleryMedia`) after
 * commit, with the ids captured up front: however many images go, the
 * request does no storage work and cannot time out half-way through it.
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

        $mediaIds = array_values($images->pluck('media_item_id')->map(static fn (mixed $id): string => (string) $id)->all());

        DB::transaction(function () use ($images, $mediaIds): void {
            $this->purger->purge('gallery', 'image', array_values($images->modelKeys()));
            GalleryImage::withoutBrandScope()->whereKey($images->modelKeys())->delete();
            $this->media->restrict($mediaIds);
            DeleteGalleryMedia::queueFor($mediaIds);
        });

        return $images->count();
    }
}
