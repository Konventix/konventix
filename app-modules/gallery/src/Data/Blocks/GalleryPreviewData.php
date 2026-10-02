<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One gallery card inside a page block: cover and the first five thumbnails.
 * Every URL is the one `GalleryImageUrls` picks, so a restricted gallery
 * never leaks a library URL.
 */
#[TypeScript]
final class GalleryPreviewData extends Data
{
    /**
     * @param  list<array{url: string, alt: string}>  $thumbs
     */
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly string $url,
        public readonly ?string $eventName,
        public readonly ?string $coverUrl,
        public readonly string $coverAlt,
        #[LiteralTypeScriptType('{ url: string; alt: string }[]')]
        public readonly array $thumbs,
    ) {}
}
