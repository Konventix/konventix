<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's category list; `entryCount` counts every question,
 * drafts included.
 */
#[TypeScript]
final class FaqCategoryRowData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $slug,
        public readonly int $entryCount,
        public readonly bool $published,
        public readonly ?string $publishedAt,
    ) {}

    public static function ofModel(FaqCategory $category): self
    {
        return new self(
            $category->id,
            $category->title,
            $category->slug,
            (int) $category->getAttribute('entries_count'),
            $category->isPublished(),
            $category->published_at?->toIso8601String(),
        );
    }
}
