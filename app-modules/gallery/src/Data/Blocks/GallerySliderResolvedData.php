<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data\Blocks;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Server-resolved props of `gallery/blocks/GallerySliderBlock`. A gallery the
 * viewer may not see, or one without ready images, is `found: false` with no
 * slides and renders nothing (D-GAL-08).
 */
#[TypeScript]
final class GallerySliderResolvedData extends Data
{
    /**
     * @param  list<SlideData>  $slides
     */
    public function __construct(
        public readonly bool $found,
        public readonly ?string $galleryName,
        public readonly ?string $galleryUrl,
        #[DataCollectionOf(SlideData::class)]
        public readonly array $slides,
        public readonly bool $autoplay,
        public readonly int $intervalSeconds,
        public readonly bool $showCaptions,
        public readonly bool $showGalleryLink,
    ) {}

    public static function hidden(): self
    {
        return new self(false, null, null, [], false, 6, true, true);
    }
}
