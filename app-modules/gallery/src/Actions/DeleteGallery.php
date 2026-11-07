<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * A gallery goes with every image (failed ones included), its files and
 * its interactions. The rows go in one transaction — the gallery never
 * stays behind emptied — and the files follow in queued slices after
 * commit (`RemoveGalleryImages`).
 */
final class DeleteGallery implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(private readonly RemoveGalleryImages $remove) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Gallery $gallery): void
    {
        $ids = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();

        DB::transaction(function () use ($gallery, $ids): void {
            $this->remove->handle($gallery, array_values($ids));
            $gallery->delete();

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.gallery-deleted', $gallery->id, $gallery->brand_id, ['images' => count($ids)]));
        });
    }
}
