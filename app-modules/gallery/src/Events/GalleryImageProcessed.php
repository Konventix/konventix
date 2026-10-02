<?php

declare(strict_types=1);

namespace Konventix\Gallery\Events;

/**
 * An uploaded image finished processing (D-GAL-05): `ready` once its
 * variants exist, `failed` when GD could not decode it. Ids and scalars
 * only.
 */
final readonly class GalleryImageProcessed
{
    /**
     * @param  'ready'|'failed'  $outcome
     */
    public function __construct(
        public string $imageId,
        public string $galleryId,
        public string $brandId,
        public string $outcome,
    ) {}
}
