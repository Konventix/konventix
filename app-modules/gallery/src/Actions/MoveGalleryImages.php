<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Jobs\RekeyGalleryMedia;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Moves images between two galleries of one brand. Interactions stay with
 * the image (its id is the subject). Into a restricted gallery the files are
 * restricted in the same transaction — the library stops serving them at
 * once — and images whose keys were handed out (they leave a public gallery,
 * or sit behind their old gallery's epoch) arrive on epoch 0, behind any
 * gallery's epoch: the target counts as "moving" and `RekeyGalleryMedia`,
 * queued after commit, moves them to fresh keys in bounded slices. Nothing
 * is re-keyed inside the web request, however many images move.
 */
final class MoveGalleryImages implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(private readonly ProtectedMedia $media) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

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
        $mediaIds = array_values($images->pluck('media_item_id')->map(static fn (mixed $id): string => (string) $id)->all());

        DB::transaction(function () use ($images, $from, $to, $rekeyIds, $mediaIds, $fromPublic, $toPublic): void {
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

            if (! $toPublic) {
                $this->media->restrict($mediaIds);
            } elseif (! $fromPublic) {
                $this->media->release($mediaIds);
            }

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.images-moved', $from->id, $from->brand_id, ['target' => $to->id, 'images' => count($mediaIds)]));
        });

        if ($rekeyIds !== []) {
            RekeyGalleryMedia::dispatch($to->id)->afterCommit();
        }

        return $images->count();
    }
}
