<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Enums\FaqVisibility;
use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Data\Concerns\OfModels;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One question in a category's console list.
 */
#[TypeScript]
final class FaqEntryRowData extends Data
{
    use OfModels;

    public function __construct(
        public readonly string $id,
        public readonly string $question,
        public readonly string $slug,
        public readonly FaqVisibility $visibility,
        public readonly bool $published,
    ) {}

    public static function ofModel(FaqEntry $entry): self
    {
        return new self($entry->id, $entry->question, $entry->slug, $entry->visibility, $entry->isPublished());
    }
}
