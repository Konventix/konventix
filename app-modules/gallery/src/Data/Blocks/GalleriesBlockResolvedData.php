<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data\Blocks;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `gallery/blocks/GalleriesBlock`: the galleries the
 * viewer may see, in order. An empty list renders nothing (D-GAL-08).
 */
#[TypeScript]
final class GalleriesBlockResolvedData extends Data
{
    /**
     * @param  list<GalleryPreviewData>  $galleries
     */
    public function __construct(
        #[DataCollectionOf(GalleryPreviewData::class)]
        public readonly array $galleries,
    ) {}
}
