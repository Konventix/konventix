<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Enums\CommentMode;
use Spatie\LaravelData\Data;

/**
 * A gallery as the token API answers it (#685): the master data the console
 * form holds, its state and the number of images. No image URL and no media
 * id: the files stay behind the console and the gallery routes, which check
 * the viewer, and an unpublished gallery's images are never handed out here.
 * `moving` says some image's files are still being moved to new keys.
 */
final class GalleryApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $slug,
        public readonly ?string $description,
        public readonly ?string $eventId,
        public readonly GalleryVisibility $visibility,
        public readonly CommentMode $commentMode,
        public readonly ?string $coverImageId,
        public readonly GalleryState $state,
        public readonly ?string $publishedAt,
        public readonly bool $moving,
        public readonly int $imageCount,
    ) {}

    public static function ofModel(Gallery $gallery, int $imageCount): self
    {
        return new self(
            id: $gallery->id,
            name: $gallery->name,
            slug: $gallery->slug,
            description: $gallery->description,
            eventId: $gallery->event_id,
            visibility: $gallery->visibility,
            commentMode: $gallery->comment_mode,
            coverImageId: $gallery->cover_image_id,
            state: $gallery->state,
            publishedAt: $gallery->published_at?->toIso8601String(),
            moving: $gallery->isMoving(),
            imageCount: $imageCount,
        );
    }
}
