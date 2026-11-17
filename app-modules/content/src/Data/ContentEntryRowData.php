<?php

declare(strict_types=1);

namespace Konventix\Content\Data;

use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\ContentEntry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of the console's entry list.
 *
 * The dates are ISO with an offset, not naked UTC digits: the console
 * renders them through `formatDateTime()` in the reader's own zone, and a
 * zone-less string is parsed as their wall clock — the console would confirm
 * the very value that is wrong (#208, #246).
 */
#[TypeScript]
final class ContentEntryRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $brandName,
        public readonly string $title,
        public readonly string $slug,
        /** Null where the entry is credited to nobody. */
        public readonly ?string $authorName,
        public readonly ?string $authorUsername,
        public readonly ContentType $type,
        public readonly PublicationState $state,
        public readonly ?string $publishedAt,
        public readonly ?string $updatedAt,
        /** Null while the entry is not live: a draft has no reader-facing page. */
        public readonly ?string $publicUrl,
    ) {}

    public static function ofModel(ContentEntry $entry, string $brandName, ?string $authorName, ?string $publicUrl, ?string $authorUsername = null): self
    {
        return new self(
            id: $entry->getKey(),
            brandName: $brandName,
            title: $entry->title,
            slug: $entry->slug,
            authorName: $authorName,
            authorUsername: $authorUsername,
            type: $entry->type,
            state: $entry->state,
            publishedAt: $entry->published_at?->toIso8601String(),
            updatedAt: $entry->updated_at?->toIso8601String(),
            publicUrl: $publicUrl,
        );
    }
}
