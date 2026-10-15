<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One category of the public help page with the questions the reader may see.
 */
#[TypeScript]
final class FaqCategoryPublicData extends Data
{
    /**
     * @param  list<FaqEntryPublicData>  $entries
     */
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $description,
        #[DataCollectionOf(FaqEntryPublicData::class)]
        public readonly array $entries,
    ) {}

    /**
     * @param  list<FaqEntryPublicData>  $entries
     */
    public static function ofCategory(FaqCategory $category, array $entries): self
    {
        return new self($category->id, $category->slug, $category->title, $category->description, $entries);
    }
}
