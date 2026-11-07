<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Jobs\RekeyGalleryMedia;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * Keeps the images' media access in step with "published and public"
 * (D-GAL-06). Leaving it: the epoch goes up, every image is restricted at
 * once — the library stops serving it on the next request — and a job
 * moves the files to new keys so URLs handed out while public, including
 * direct bucket URLs, stop working; the console shows "moving" until it is
 * done. Entering it: the images are released and get library URLs. Failed
 * and pending images are covered too: their originals sit on the same keys.
 */
final class SyncGalleryMediaAccess implements AuthorizesRows, AuthorizingAction, DryRunSafe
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

    public function handle(Gallery $gallery, bool $wasServedPublicly): void
    {
        $isServedPublicly = $gallery->isServedPublicly();

        if ($wasServedPublicly === $isServedPublicly) {
            return;
        }

        $mediaIds = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->pluck('media_item_id')->map(static fn (mixed $id): string => (string) $id)->all();
        $mediaIds = array_values($mediaIds);

        if ($isServedPublicly) {
            $this->media->release($mediaIds);

            return;
        }

        $gallery->forceFill(['storage_epoch' => $gallery->storage_epoch + 1])->save();
        $this->media->restrict($mediaIds);

        DB::afterCommit(static fn () => RekeyGalleryMedia::dispatch($gallery->id));
    }
}
