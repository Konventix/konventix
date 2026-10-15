<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Enums\FaqVisibility;
use Konventix\Faq\Models\FaqEntry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The question form's initial values.
 */
#[TypeScript]
final class FaqEntryEditData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $categoryId,
        public readonly string $question,
        public readonly string $slug,
        public readonly string $answer,
        public readonly FaqVisibility $visibility,
        public readonly bool $published,
    ) {}

    public static function ofModel(FaqEntry $entry): self
    {
        return new self($entry->id, $entry->category_id, $entry->question, $entry->slug, $entry->answer, $entry->visibility, $entry->isPublished());
    }
}
