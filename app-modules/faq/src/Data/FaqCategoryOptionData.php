<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A category in the question editor's "move to" list.
 */
#[TypeScript]
final class FaqCategoryOptionData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $title,
    ) {}

    public static function ofModel(FaqCategory $category): self
    {
        return new self($category->id, $category->title);
    }
}
