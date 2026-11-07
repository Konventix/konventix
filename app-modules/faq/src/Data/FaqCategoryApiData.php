<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Spatie\LaravelData\Data;

/** A FAQ category as the token API answers it (#461, #750). */
final class FaqCategoryApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $reference,
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $description,
        public readonly int $position,
        public readonly bool $published,
    ) {}

    public static function ofModel(FaqCategory $category): self
    {
        return new self(
            id: (string) $category->getKey(),
            reference: $category->reference,
            slug: $category->slug,
            title: $category->title,
            description: $category->description,
            position: $category->position,
            published: $category->isPublished(),
        );
    }
}
