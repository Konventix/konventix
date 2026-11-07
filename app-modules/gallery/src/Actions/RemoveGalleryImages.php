<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Jobs\DeleteGalleryMedia;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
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
 *
 * `DryRunSafe` because of exactly that: no file is touched inside the
 * transaction, and the delete jobs are queued after commit, so a dry run (a
 * rolled-back transaction, queue faked by `DryRunContext`) leaves rows, media
 * and files as they were (#685).
 */
final class RemoveGalleryImages implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(private readonly ProtectedMedia $media, private readonly SubjectPurger $purger) {}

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
    public function handle(Gallery $gallery, array $imageIds): int
    {
        $images = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->whereKey($imageIds)->get();

        if ($images->isEmpty()) {
            return 0;
        }

        $mediaIds = array_values($images->pluck('media_item_id')->map(static fn (mixed $id): string => (string) $id)->all());

        DB::transaction(function () use ($images, $mediaIds, $gallery): void {
            $this->purger->purge('gallery', 'image', array_values($images->modelKeys()));
            GalleryImage::withoutBrandScope()->whereKey($images->modelKeys())->delete();
            $this->media->restrict($mediaIds);
            DeleteGalleryMedia::queueFor($mediaIds);

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.images-removed', $gallery->id, $gallery->brand_id, ['images' => count($mediaIds)]));
        });

        return $images->count();
    }
}
