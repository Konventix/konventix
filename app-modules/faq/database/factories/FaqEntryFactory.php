<?php

declare(strict_types=1);

namespace Konventix\Faq\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Konventix\Faq\Models\FaqEntry;

/**
 * No `brand_id`: `BelongsToBrand` stamps it from the brand in context. Pass
 * `category_id`. Rows are drafts unless `published()` is used.
 *
 * @extends Factory<FaqEntry>
 */
class FaqEntryFactory extends Factory
{
    /** @var class-string<FaqEntry> */
    protected $model = FaqEntry::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $question = rtrim(fake()->sentence(4), '.').'?';

        return [
            'question' => $question,
            'slug' => Str::slug($question).'-'.Str::lower(Str::random(5)),
            'answer' => 'Antwort',
            'visibility' => 'public',
            'position' => 0,
        ];
    }

    public function published(): static
    {
        return $this->state(fn (array $attributes): array => ['published_at' => now()]);
    }

    public function members(): static
    {
        return $this->state(fn (array $attributes): array => ['visibility' => 'members']);
    }
}
