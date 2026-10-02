<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One slide of the "Gallery slider" block: the large variant, through the URL
 * `GalleryImageUrls` picks, so a restricted gallery never leaks a library URL.
 */
#[TypeScript]
final class SlideData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $url,
        public readonly string $alt,
        public readonly ?string $caption,
    ) {}
}
