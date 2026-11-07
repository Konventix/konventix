<?php

declare(strict_types=1);

namespace Konventix\Content\Data;

use Konventix\Content\Models\ContentEntry;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One article in the "latest news" block as the page renders it: enough for
 * a headline, a teaser and a link. `published_at` keeps the block's own
 * snake_case key, which pages already read.
 */
#[TypeScript]
final class LatestNewsEntryData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $title,
        public readonly ?string $teaser,
        public readonly ?string $published_at,
    ) {}

    public static function ofModel(ContentEntry $entry): self
    {
        return new self(
            id: $entry->id,
            slug: $entry->slug,
            title: $entry->title,
            teaser: $entry->teaser,
            published_at: $entry->published_at?->toIso8601String(),
        );
    }
}
