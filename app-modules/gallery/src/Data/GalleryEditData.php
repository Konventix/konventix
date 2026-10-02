<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Enums\CommentMode;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A gallery as the console's edit page loads it: the master data, its state
 * and every image in grid order.
 */
#[TypeScript]
final class GalleryEditData extends Data
{
    /**
     * @param  list<GalleryImageRowData>  $images
     */
    public function __construct(
        public readonly string $id,
        public readonly string $brandId,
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
        #[DataCollectionOf(GalleryImageRowData::class)]
        public readonly array $images,
    ) {}

    /**
     * @param  list<GalleryImageRowData>  $images
     */
    public static function ofModel(Gallery $gallery, array $images): self
    {
        return new self(
            id: $gallery->id,
            brandId: $gallery->brand_id,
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
            images: $images,
        );
    }
}
