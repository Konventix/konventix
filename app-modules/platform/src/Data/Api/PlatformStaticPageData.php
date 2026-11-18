<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Enums\PageVisibility;
use Konventix\Platform\Models\StaticPage;
use Spatie\LaravelData\Data;

/**
 * A static page as the token API answers it (#741): its fields and the block
 * composition the console's composer saves, already validated and cleaned by
 * the block types when it was written.
 */
final class PlatformStaticPageData extends Data
{
    /** @param  list<array<string, mixed>>  $blocks */
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $title,
        public readonly bool $published,
        public readonly PageVisibility $visibility,
        public readonly bool $commentsEnabled,
        public readonly array $blocks,
    ) {}

    public static function ofModel(StaticPage $page): self
    {
        return new self(
            id: (string) $page->getKey(),
            slug: $page->slug,
            title: $page->title,
            published: $page->published_at !== null,
            visibility: $page->visibility,
            commentsEnabled: $page->comments_enabled,
            blocks: array_values($page->blocks?->toArray() ?? []),
        );
    }
}
