<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;

/**
 * How many images a reorder, move or removal touched (#685). A move or removal
 * of images that are not in the gallery counts none; a reorder refuses them.
 */
final class GalleryImagesAffectedData extends Data
{
    public function __construct(public readonly int $count) {}
}
