<?php

declare(strict_types=1);

namespace Konventix\Faq\Data;

use Konventix\Faq\Models\FaqEntry;
use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The question form, create and edit alike. `categoryId` is read on update
 * only (a changed value moves the question); on create the category is the
 * Action's argument.
 */
#[TypeScript]
final class FaqEntryInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(300)]
        public readonly string $question,
        #[Nullable, StringType, Max(140), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/')]
        public readonly ?string $slug = null,
        #[Required, StringType, Max(20000)]
        public readonly string $answer = '',
        #[Required, In('public', 'members')]
        public readonly string $visibility = 'public',
        #[BooleanType]
        public readonly bool $published = false,
        #[Nullable, Ulid]
        public readonly ?string $categoryId = null,
    ) {}

    public static function ofEntry(FaqEntry $entry, ?bool $published = null): self
    {
        return new self($entry->question, $entry->slug, $entry->answer, $entry->visibility->value, $published ?? $entry->isPublished(), $entry->category_id);
    }
}
