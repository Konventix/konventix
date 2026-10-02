<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Moves images between two galleries of one brand. Interactions stay with
 * the image (its id is the subject). Into a restricted gallery from a
 * public one the files are restricted and re-keyed on the spot — an
 * organiser moves a handful, not thousands.
 */
final class MoveGalleryImages
{
    public function __construct(private readonly ProtectedMedia $media) {}

    /**
     * @param  list<string>  $imageIds
     */
    public function handle(Gallery $from, Gallery $to, array $imageIds): int
    {
        if ($from->brand_id !== $to->brand_id) {
            throw GalleryRefused::notSameBrand();
        }

        $images = GalleryImage::withoutBrandScope()->where('gallery_id', $from->id)->whereKey($imageIds)->get();

        if ($images->isEmpty() || $from->is($to)) {
            return 0;
        }

        $fromPublic = $from->isServedPublicly();
        $toPublic = $to->isServedPublicly();

        // An image still behind its gallery's epoch is on keys that were public.
        $rekeyIds = $toPublic ? [] : $images->filter(fn (GalleryImage $image): bool => $fromPublic || $image->storage_epoch < $from->storage_epoch)->modelKeys();

        // Images that must still be re-keyed move on epoch 0, stamped with the
        // target's only after their rekey succeeded: a throw leaves them behind
        // any epoch, so RekeyGalleryMedia of the target catches them later.
        DB::transaction(function () use ($images, $from, $to, $rekeyIds): void {
            foreach ($images as $image) {
                $image->forceFill([
                    'gallery_id' => $to->id,
                    'storage_epoch' => in_array($image->id, $rekeyIds, true) ? 0 : $to->storage_epoch,
                    'sort_key' => GalleryImage::sortKeyFor($image->captured_at, $image->id),
                ])->save();
            }

            if ($from->cover_image_id !== null && $images->contains('id', $from->cover_image_id)) {
                $from->forceFill(['cover_image_id' => null])->save();
            }
        });

        $mediaIds = array_values($images->pluck('media_item_id')->map(static fn (mixed $id): string => (string) $id)->all());

        if (! $toPublic) {
            $this->media->restrict($mediaIds);

            foreach ($images as $image) {
                if (in_array($image->id, $rekeyIds, true)) {
                    $this->media->rekey($image->media_item_id);
                    $image->forceFill(['storage_epoch' => $to->storage_epoch])->save();
                }
            }
        } elseif (! $fromPublic) {
            $this->media->release($mediaIds);
        }

        return $images->count();
    }
}
