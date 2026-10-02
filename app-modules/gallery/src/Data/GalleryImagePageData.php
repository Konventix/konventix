<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One cursor page of the public grid; `nextCursor` is null on the last page.
 */
#[TypeScript]
final class GalleryImagePageData extends Data
{
    /**
     * @param  list<GalleryImageData>  $images
     */
    public function __construct(
        public readonly array $images,
        public readonly ?string $nextCursor,
    ) {}
}
