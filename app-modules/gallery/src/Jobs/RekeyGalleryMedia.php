<?php

declare(strict_types=1);

namespace Konventix\Gallery\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * D-GAL-06: every image behind the gallery's epoch moves to fresh keys and
 * catches up. Idempotent per image — a retry skips what moved.
 */
final class RekeyGalleryMedia implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /**
     * @param  int  $chunk  rows per page; paging is by id because each
     *                      handled row leaves the epoch filter
     */
    public function __construct(public readonly string $galleryId, public readonly int $chunk = 500) {}

    public function handle(ProtectedMedia $media): void
    {
        $gallery = Gallery::withoutBrandScope()->find($this->galleryId);

        if ($gallery === null) {
            return;
        }

        GalleryImage::withoutBrandScope()
            ->where('gallery_id', $gallery->id)
            ->where('storage_epoch', '<', $gallery->storage_epoch)
            ->lazyById($this->chunk)
            ->each(function (GalleryImage $image) use ($gallery, $media): void {
                $media->rekey($image->media_item_id);
                $image->forceFill(['storage_epoch' => $gallery->storage_epoch])->save();
            });
    }
}
