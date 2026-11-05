<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Models\MediaItem;
use Spatie\LaravelData\Data;

/**
 * One file of a brand's media library as the token API lists it (#664): just
 * enough to choose it by id. The name, the type and, for a picture, its size
 * in pixels and whether it is landscape (what Sponsoring's logo rule asks).
 * No URL, disk or path: the library's doorway keeps those inside Platform
 * (ADR-0035), and a consumer that stores the id gets a URL from its own data.
 *
 * `width`, `height` and `landscape` are null for a file that is no picture or
 * whose bytes cannot be measured.
 */
final class MediaListItemData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $mimeType,
        public readonly int $sizeBytes,
        public readonly ?string $altText,
        public readonly ?int $width,
        public readonly ?int $height,
        public readonly ?bool $landscape,
        public readonly ?string $uploadedAt,
    ) {}

    public static function fromModel(MediaItem $item, MediaLibrary $library): self
    {
        $size = str_starts_with($item->mime_type, 'image/') ? $library->dimensionsOf((string) $item->getKey()) : null;

        return new self(
            id: (string) $item->getKey(),
            name: $item->original_filename,
            mimeType: $item->mime_type,
            sizeBytes: $item->size_bytes,
            altText: $item->alt_text,
            width: $size['width'] ?? null,
            height: $size['height'] ?? null,
            // The same judgement as `GuardsSponsorLogos`: wider than tall.
            landscape: $size === null ? null : $size['width'] > $size['height'],
            uploadedAt: $item->created_at?->toIso8601String(),
        );
    }
}
