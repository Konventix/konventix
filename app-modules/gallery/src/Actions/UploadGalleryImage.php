<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Jobs\ProcessGalleryImage;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Media\MediaAccess;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;

/**
 * One file of a bulk upload (D-GAL-03/04): the original goes to the brand's
 * disk through Platform's protected door — `public` only while the gallery
 * is published and public, `protected` otherwise — the image row waits as
 * `pending`, and the processing job is queued after the commit. The image
 * appears publicly once its variants exist (D-GAL-05). The client's file
 * name is kept, stripped of path and control characters and cut to 255, so
 * the console's original download has a name to wear.
 */
final class UploadGalleryImage implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly ProtectedMedia $media, private readonly MediaLibrary $library) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public static function sanitizeFilename(string $name): ?string
    {
        $base = basename(str_replace('\\', '/', $name));
        $clean = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', '', $base));

        return trim($clean, '.') === '' ? null : mb_substr($clean, 0, 255);
    }

    public function handle(Gallery $gallery, UploadedFile $file, ?string $uploadedByUserId): GalleryImage
    {
        $mediaId = $this->media->store($gallery->brand_id, $file, $gallery->isServedPublicly() ? MediaAccess::Public : MediaAccess::Protected, $uploadedByUserId);

        return DB::transaction(function () use ($gallery, $file, $mediaId): GalleryImage {
            $id = (string) Str::ulid();
            $image = new GalleryImage(['media_item_id' => $mediaId, 'original_filename' => self::sanitizeFilename($file->getClientOriginalName())]);
            $image->forceFill([
                'id' => $id,
                'brand_id' => $gallery->brand_id,
                'gallery_id' => $gallery->id,
                'sort_key' => GalleryImage::sortKeyFor(null, $id),
                'processing_state' => ImageProcessingState::Pending,
                'storage_epoch' => $gallery->storage_epoch,
            ])->save();

            $this->library->recordUsage($mediaId, 'gallery', 'image', $id);

            DB::afterCommit(static fn () => ProcessGalleryImage::dispatch($id));

            return $image;
        });
    }
}
