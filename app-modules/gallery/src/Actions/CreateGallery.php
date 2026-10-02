<?php

declare(strict_types=1);

namespace Konventix\Gallery\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Gallery\Actions\Concerns\WritesGalleryInput;
use Konventix\Gallery\Data\GalleryInput;
use Konventix\Gallery\Models\Gallery;

/**
 * A new gallery starts as a draft (D-GAL-01); publishing is its own step.
 */
final class CreateGallery
{
    use WritesGalleryInput;

    public function handle(string $brandId, GalleryInput $input): Gallery
    {
        return DB::transaction(fn (): Gallery => $this->write($brandId, null, $input));
    }
}
