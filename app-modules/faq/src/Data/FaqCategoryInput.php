<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The category form, create and edit alike. A blank slug is generated from the
 * title; `published` is the publish switch (D-FAQ-04).
 */
#[TypeScript]
final class FaqCategoryInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $title,
        #[Nullable, StringType, Max(140), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly ?string $slug = null,
        #[Nullable, StringType, Max(500)]
        public readonly ?string $description = null,
        #[BooleanType]
        public readonly bool $published = false,
    ) {}

    public static function ofCategory(FaqCategory $category, ?bool $published = null): self
    {
        return new self($category->title, $category->slug, $category->description, $published ?? $category->isPublished());
    }
}
