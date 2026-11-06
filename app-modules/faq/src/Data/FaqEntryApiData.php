<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqEntry;
use Spatie\LaravelData\Data;

/**
 * A FAQ question as the token API answers it (#461, #750). `categoryId` is what
 * a write names; `categoryReference` is the importer's key for the same category.
 */
final class FaqEntryApiData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $reference,
        public readonly string $categoryId,
        public readonly ?string $categoryReference,
        public readonly string $question,
        public readonly string $slug,
        public readonly string $answer,
        public readonly string $visibility,
        public readonly int $position,
        public readonly bool $published,
    ) {}

    public static function ofModel(FaqEntry $entry): self
    {
        return new self(
            id: (string) $entry->getKey(),
            reference: $entry->reference,
            categoryId: $entry->category_id,
            categoryReference: $entry->category->reference,
            question: $entry->question,
            slug: $entry->slug,
            answer: $entry->answer,
            visibility: $entry->visibility->value,
            position: $entry->position,
            published: $entry->isPublished(),
        );
    }
}
