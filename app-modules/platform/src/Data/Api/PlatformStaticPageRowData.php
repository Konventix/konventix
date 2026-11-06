<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Enums\PageVisibility;
use Konventix\Platform\Models\StaticPage;
use Spatie\LaravelData\Data;

/** One row of a brand's page list (#741): the fields the console's pages table shows, no blocks. */
final class PlatformStaticPageRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly string $title,
        public readonly bool $published,
        public readonly PageVisibility $visibility,
        public readonly ?string $updatedAt,
    ) {}

    public static function ofModel(StaticPage $page): self
    {
        return new self((string) $page->getKey(), $page->slug, $page->title, $page->published_at !== null, $page->visibility, $page->updated_at?->toIso8601String());
    }
}
