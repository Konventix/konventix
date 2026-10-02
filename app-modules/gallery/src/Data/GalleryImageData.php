<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One image of the public grid: thumb and large URLs, alt text, like count and its 1-based place in the gallery.
 */
#[TypeScript]
final class GalleryImageData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $thumbUrl,
        public readonly string $largeUrl,
        public readonly string $alt,
        public readonly ?string $caption,
        public readonly int $likeCount,
        public readonly int $position,
    ) {}
}
