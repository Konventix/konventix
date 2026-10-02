<?php

declare(strict_types=1);

namespace Konventix\Gallery\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Gallery\Models\Gallery;

/**
 * No `brand_id`: `BelongsToBrand` stamps it from the brand in context.
 * Draft, public, comments open by the model's defaults.
 *
 * @extends Factory<Gallery>
 */
class GalleryFactory extends Factory
{
    /** @var class-string<Gallery> */
    protected $model = Gallery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->sentence(3);

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => ['state' => GalleryState::Published, 'published_at' => now()]);
    }

    public function visibility(GalleryVisibility $visibility): static
    {
        return $this->state(fn (array $attributes): array => ['visibility' => $visibility]);
    }

    public function forEvent(string $eventId): static
    {
        return $this->state(fn (array $attributes): array => ['event_id' => $eventId]);
    }
}
