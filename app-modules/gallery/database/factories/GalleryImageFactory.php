<?php

declare(strict_types=1);

namespace Konventix\Gallery\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Gallery\Enums\ImageProcessingState;
use Konventix\Gallery\Models\GalleryImage;

/**
 * No `brand_id` (stamped from the brand in context). The media id is a bare
 * ULID with no media row behind it (this module never imports Platform's
 * MediaItem model): `galleryReadyImage()` in the test helpers stores a real
 * one.
 *
 * @extends Factory<GalleryImage>
 */
class GalleryImageFactory extends Factory
{
    /** @var class-string<GalleryImage> */
    protected $model = GalleryImage::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'media_item_id' => (string) Str::ulid(),
            'sort_key' => GalleryImage::sortKeyFor(null, (string) Str::ulid()),
            'processing_state' => ImageProcessingState::Pending,
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes): array => ['processing_state' => ImageProcessingState::Ready]);
    }
}
