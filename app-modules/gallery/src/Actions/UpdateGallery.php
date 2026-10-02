<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\WritesGalleryInput;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Models\Gallery;

/**
 * Saves the master data; a visibility change that moves the gallery in or
 * out of "published and public" re-keys its images (D-GAL-06).
 */
final class UpdateGallery
{
    use WritesGalleryInput;

    public function __construct(private readonly SyncGalleryMediaAccess $sync) {}

    public function handle(Gallery $gallery, GalleryInput $input): Gallery
    {
        return DB::transaction(function () use ($gallery, $input): Gallery {
            $was = $gallery->isServedPublicly();
            $gallery = $this->write($gallery->brand_id, $gallery, $input);
            $this->sync->handle($gallery->refresh(), $was);

            return $gallery->refresh();
        });
    }
}
