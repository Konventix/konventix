<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Exceptions\GalleryRefused;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Publishing needs at least one processed image (D-GAL-01).
 */
final class PublishGallery implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;

    public function __construct(private readonly SyncGalleryMediaAccess $sync) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(Gallery $gallery): Gallery
    {
        return DB::transaction(function () use ($gallery): Gallery {
            if (! $gallery->readyImages()->withoutGlobalScopes()->exists()) {
                throw GalleryRefused::noReadyImage();
            }

            $was = $gallery->isServedPublicly();
            $gallery->forceFill(['state' => GalleryState::Published, 'published_at' => $gallery->published_at ?? now()])->save();
            $this->sync->handle($gallery, $was);

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.gallery-published', $gallery->id, $gallery->brand_id));

            return $gallery->refresh();
        });
    }
}
