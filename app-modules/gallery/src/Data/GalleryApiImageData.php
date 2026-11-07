<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Models\GalleryImage;
use Spatie\LaravelData\Data;

/**
 * One image of a gallery as the token API answers it (#685): metadata only,
 * in grid order, every processing state. The caption, alt text and the name
 * the file was uploaded under can name the people on the photo, so the list
 * is a personal-data read; the picture itself is never served here.
 */
final class GalleryApiImageData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $galleryId,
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
            galleryId: $image->gallery_id,
            caption: $image->caption,
            altText: $image->alt_text,
            processingState: $image->processing_state,
            capturedAt: $image->captured_at?->toIso8601String(),
            originalFilename: $image->original_filename ?? '',
        );
    }
}
