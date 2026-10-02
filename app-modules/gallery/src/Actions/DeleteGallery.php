<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Models\Gallery;
use Konventix\Gallery\Models\GalleryImage;

/**
 * A gallery goes with every image (failed ones included), its files and
 * its interactions. The rows go in one transaction — the gallery never
 * stays behind emptied — and the files follow in queued slices after
 * commit (`RemoveGalleryImages`).
 */
final class DeleteGallery
{
    public function __construct(private readonly RemoveGalleryImages $remove) {}

    public function handle(Gallery $gallery): void
    {
        $ids = GalleryImage::withoutBrandScope()->where('gallery_id', $gallery->id)->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();

        DB::transaction(function () use ($gallery, $ids): void {
            $this->remove->handle($gallery, array_values($ids));
            $gallery->delete();
        });
    }
}
