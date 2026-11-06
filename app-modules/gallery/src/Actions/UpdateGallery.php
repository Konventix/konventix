<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Actions\Concerns\WritesGalleryInput;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Saves the master data; a visibility change that moves the gallery in or
 * out of "published and public" re-keys its images (D-GAL-06).
 */
final class UpdateGallery implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use WritesGalleryInput;

    public function __construct(private readonly SyncGalleryMediaAccess $sync) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Gallery $gallery, GalleryInput $input): Gallery
    {
        return DB::transaction(function () use ($gallery, $input): Gallery {
            $was = $gallery->isServedPublicly();
            $gallery = $this->write($gallery->brand_id, $gallery, $input);
            $this->sync->handle($gallery->refresh(), $was);

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.gallery-updated', $gallery->id, $gallery->brand_id, ['visibility' => $gallery->visibility->value]));

            return $gallery->refresh();
        });
    }
}
