<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * No `brand_id`: `BelongsToBrand` stamps it from the brand in context. The
 * factory logo is a bare ULID with no media row or file behind it (this
 * module never imports Platform's MediaItem model): a test that needs a real
 * library item creates one itself and passes its id as `logo_media_id`.
 *
 * @extends Factory<Sponsor>
 */
class SponsorFactory extends Factory
{
    /** @var class-string<Sponsor> */
    protected $model = Sponsor::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->company(),
            'url' => 'https://'.fake()->domainName(),
            'logo_media_id' => (string) Str::ulid(),
            'logo_dark_media_id' => null,
            'description' => null,
            'active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => ['active' => false]);
    }
}
