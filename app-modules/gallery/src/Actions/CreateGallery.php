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
 * A new gallery starts as a draft (D-GAL-01); publishing is its own step.
 */
final class CreateGallery implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleBrand;
    use WritesGalleryInput;

    public static function capability(): BackedEnum
    {
        return Permission::ManageGalleries;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnBrand($actor, (string) ($arguments[0] ?? ''));
    }

    public function handle(string $brandId, GalleryInput $input): Gallery
    {
        return DB::transaction(function () use ($brandId, $input): Gallery {
            $gallery = $this->write($brandId, null, $input);

            AfterCommit::dispatch(new GalleryActionRecorded('gallery.gallery-created', $gallery->id, $brandId, ['name' => $gallery->name]));

            return $gallery;
        });
    }
}
