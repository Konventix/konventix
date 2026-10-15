<?php

declare(strict_types=1);

namespace Konventix\Faq\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Faq\Models\FaqCategory;

/**
 * No `brand_id`: `BelongsToBrand` stamps it from the brand in context. Rows are
 * drafts unless `published()` is used.
 *
 * @extends Factory<FaqCategory>
 */
class FaqCategoryFactory extends Factory
{
    /** @var class-string<FaqCategory> */
    protected $model = FaqCategory::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $title = ucfirst(fake()->word()).' '.fake()->word();

        return [
            'title' => $title,
            'slug' => Str::slug($title).'-'.Str::lower(Str::random(5)),
            'position' => 0,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => ['published_at' => now()]);
    }
}
