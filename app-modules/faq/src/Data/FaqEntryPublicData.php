<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqEntry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One question on the public help page; `answerHtml` is the answer rendered
 * through `FaqMarkdown` (raw HTML stripped, unsafe links refused).
 */
#[TypeScript]
final class FaqEntryPublicData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $question,
        public readonly string $answerHtml,
        public readonly string $visibility,
    ) {}

    public static function ofEntry(FaqEntry $entry, string $answerHtml): self
    {
        return new self($entry->id, $entry->slug, $entry->question, $answerHtml, $entry->visibility->value);
    }
}
