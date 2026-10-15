<?php

declare(strict_types=1);

namespace Konventix\Faq\Support;

use Konventix\Faq\Models\FaqEntry;
use Konventix\Platform\Media\MediaLibrary;

/**
 * Keeps the media library's usage references in step with the `media:` images
 * an answer embeds, so the library refuses deleting a picture a question still
 * shows (ADR-0035). Usage key: module `faq`, type `entry`, the entry's ULID.
 * Not a singleton: it holds the request-scoped {@see MediaLibrary}.
 */
final class FaqMediaUsages
{
    public function __construct(private readonly FaqMarkdown $markdown, private readonly MediaLibrary $library) {}

    public function sync(FaqEntry $entry, string $previousAnswer): void
    {
        $brandId = (string) $entry->getAttributes()['brand_id'];
        $after = array_values(array_filter(
            $this->markdown->mediaIds($entry->answer),
            fn (string $id): bool => $this->library->isLibraryImageOf($id, $brandId),
        ));

        foreach (array_diff($this->markdown->mediaIds($previousAnswer), $after) as $released) {
            $this->library->releaseUsage($released, 'faq', 'entry', (string) $entry->getKey());
        }

        foreach ($after as $worn) {
            $this->library->recordUsage($worn, 'faq', 'entry', (string) $entry->getKey());
        }
    }

    public function releaseAll(FaqEntry $entry): void
    {
        foreach ($this->markdown->mediaIds($entry->answer) as $id) {
            $this->library->releaseUsage($id, 'faq', 'entry', (string) $entry->getKey());
        }
    }
}
