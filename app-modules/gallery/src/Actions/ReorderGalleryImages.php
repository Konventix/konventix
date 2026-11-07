<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * The organiser's order: `m…` sort keys sort before the capture-time ones,
 * so the listed images lead in the given order.
 */
final class ReorderGalleryImages implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @param  list<string>  $orderedIds
     */
    public function handle(Gallery $gallery, array $orderedIds): void
    {
        $known = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->whereKey($orderedIds)->count();

        if ($known !== count(array_unique($orderedIds))) {
            throw GalleryRefused::unknownImage();
        }

        DB::transaction(function () use ($gallery, $orderedIds): void {
            foreach ($orderedIds as $index => $id) {
                GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->whereKey($id)->update(['sort_key' => GalleryImage::manualSortKey($index)]);
            }

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.images-reordered', $gallery->id, $gallery->brand_id, ['images' => count($orderedIds)]));
        });
    }
}
