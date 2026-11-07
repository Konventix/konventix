<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\Permission;
use Konventix\Gallery\Events\GalleryActionRecorded;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;

/**
 * Back to draft; `published_at` is kept so a republish keeps its date.
 */
final class UnpublishGallery implements AuthorizesRows, AuthorizingAction, DryRunSafe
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
            $was = $gallery->isServedPublicly();
            $gallery->forceFill(['state' => GalleryState::Draft])->save();
            $this->sync->handle($gallery, $was);

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.gallery-unpublished', $gallery->id, $gallery->brand_id));

            return $gallery->refresh();
        });
    }
}
