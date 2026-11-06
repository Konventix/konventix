<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Media\GalleryImageUrls;
use Konventix\Gallery\Models\GalleryImage;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One image as the console's grid renders it: the preview thumb once it is
 * ready, the state while it is not, and the name it was uploaded under.
 */
#[TypeScript]
final class GalleryImageRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $thumbUrl,
        public readonly ?string $caption,
        public readonly ?string $altText,
        public readonly ImageProcessingState $processingState,
        public readonly ?string $capturedAt,
        public readonly string $originalFilename,
    ) {}

    public static function ofModel(GalleryImage $image): self
    {
        return new self(
            id: $image->id,
            thumbUrl: $image->processing_state === ImageProcessingState::Ready ? GalleryImageUrls::preview($image, 'thumb') : null,
            caption: $image->caption,
            altText: $image->alt_text,
            processingState: $image->processing_state,
            capturedAt: $image->captured_at?->toIso8601String(),
            originalFilename: $image->original_filename ?? '',
        );
    }

    /**
     * @param  iterable<GalleryImage>  $images
     * @return list<self>
     */
    public static function ofModels(iterable $images): array
    {
        $rows = [];

        foreach ($images as $image) {
            $rows[] = self::ofModel($image);
        }

        return $rows;
    }
}
