<?php

declare(strict_types=1);

namespace Konventix\Gallery\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Events\GalleryImageProcessed;
use Konventix\Gallery\Media\GalleryVariants;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;
use Throwable;

/**
 * D-GAL-05: capture time first, then EXIF-free variants, then ready. A
 * manually sorted gallery keeps the organiser's keys. Afterwards the
 * gallery is read again: if it turned restricted (or unpublished) while
 * this image waited, the image is restricted and moved onto fresh keys
 * before anybody can learn the old ones (Review Focus 3).
 */
final class ProcessGalleryImage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $imageId) {}

    public function handle(ProtectedMedia $media): void
    {
        $image = GalleryImage::withoutBrandScope()->find($this->imageId);

        if ($image === null || $image->processing_state !== ImageProcessingState::Pending) {
            return;
        }

        $capturedAt = $media->captureTime($image->media_item_id);

        if (! $media->renderVariants($image->media_item_id, GalleryVariants::specs())) {
            $image->forceFill(['processing_state' => ImageProcessingState::Failed])->save();
            event(new GalleryImageProcessed($image->id, $image->gallery_id, $image->brand_id, 'failed'));

            return;
        }

        // Access and keys settle before the image counts as ready: a throw in
        // between leaves it pending, so the retry runs this whole step again
        // instead of skipping a ready image that is still public on old keys.
        $gallery = Gallery::withoutBrandScope()->findOrFail($image->gallery_id);

        if (! $gallery->isServedPublicly()) {
            $media->restrict([$image->media_item_id]);
        }

        if ($image->storage_epoch < $gallery->storage_epoch) {
            $media->rekey($image->media_item_id);
        }

        $image->forceFill([
            'processing_state' => ImageProcessingState::Ready,
            'captured_at' => $capturedAt,
            'storage_epoch' => max($image->storage_epoch, $gallery->storage_epoch),
            'sort_key' => str_starts_with($image->sort_key, 'm') ? $image->sort_key : GalleryImage::sortKeyFor($capturedAt, $image->id),
        ])->save();

        event(new GalleryImageProcessed($image->id, $image->gallery_id, $image->brand_id, 'ready'));
    }

    /**
     * Three attempts spent (a decoder that throws rather than answers
     * false): the image is failed and counted, never pending forever.
     */
    public function failed(?Throwable $exception = null): void
    {
        $image = GalleryImage::withoutBrandScope()->find($this->imageId);

        if ($image === null || $image->processing_state !== ImageProcessingState::Pending) {
            return;
        }

        $image->forceFill(['processing_state' => ImageProcessingState::Failed])->save();
        event(new GalleryImageProcessed($image->id, $image->gallery_id, $image->brand_id, 'failed'));
    }
}
