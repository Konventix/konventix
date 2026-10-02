<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One gallery card on the public index.
 */
#[TypeScript]
final class GalleryTileData extends Data
{
    public function __construct(
        public readonly string $slug,
        public readonly string $name,
        public readonly ?string $eventName,
        public readonly int $imageCount,
        public readonly ?string $coverUrl,
        public readonly string $coverAlt,
    ) {}
}
