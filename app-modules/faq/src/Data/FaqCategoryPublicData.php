<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqCategory;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Faq\Support\FaqMarkdown;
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
     * The help page's list: every category with its questions, answers
     * rendered for the brand.
     *
     * @param  iterable<FaqCategory>  $categories
     * @param  array<string, iterable<FaqEntry>>  $entriesByCategory  keyed by category id
     * @return list<self>
     */
    public static function ofCategories(iterable $categories, array $entriesByCategory, FaqMarkdown $markdown, string $brandId): array
    {
        $rows = [];

        foreach ($categories as $category) {
            $entries = [];

            foreach ($entriesByCategory[$category->id] ?? [] as $entry) {
                $entries[] = FaqEntryPublicData::ofEntry($entry, $markdown->toHtml($entry->answer, $brandId));
            }

            $rows[] = self::ofCategory($category, $entries);
        }

        return $rows;
    }

    /**
     * @param  list<FaqEntryPublicData>  $entries
     */
    public static function ofCategory(FaqCategory $category, array $entries): self
    {
        return new self($category->id, $category->slug, $category->title, $category->description, $entries);
    }
}
