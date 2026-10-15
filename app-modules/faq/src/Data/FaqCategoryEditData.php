<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The category form's initial values.
 */
#[TypeScript]
final class FaqCategoryEditData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $slug,
        public readonly string $description,
        public readonly bool $published,
    ) {}

    public static function ofModel(FaqCategory $category): self
    {
        return new self($category->id, $category->title, $category->slug, $category->description ?? '', $category->isPublished());
    }
}
