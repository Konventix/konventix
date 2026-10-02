<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Gallery slider" block (#412): one gallery ULID and
 * the slider's options. What a viewer may see is decided when the block
 * resolves, never here (D-GAL-08).
 */
#[TypeScript]
final class GallerySliderBlockData extends Data
{
    public function __construct(
        public readonly string $galleryId = '',
        public readonly bool $autoplay = false,
        public readonly int $intervalSeconds = 6,
        public readonly bool $showCaptions = true,
        public readonly bool $showGalleryLink = true,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'galleryId' => ['nullable', 'string', 'ulid'],
            'autoplay' => ['required', 'boolean'],
            'intervalSeconds' => ['required', 'integer', 'min:3', 'max:20'],
            'showCaptions' => ['required', 'boolean'],
            'showGalleryLink' => ['required', 'boolean'],
        ];
    }
}
