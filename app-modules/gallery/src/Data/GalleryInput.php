<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\GalleryVisibility;
use Konventix\Platform\Enums\CommentMode;
use Spatie\LaravelData\Attributes\Validation\Enum;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\NotIn;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A gallery's master data (D-GAL-01) — the console form's one Data object
 * (ADR-0009). `media` is reserved: `/gallery/media/…` is the delivery
 * route. Rules that need the database (slug per brand, a known event, a
 * cover from this gallery) are the actions' (`GalleryRefused`).
 */
#[TypeScript]
final class GalleryInput extends Data
{
    public function __construct(
        #[Required, Max(120)]
        public readonly string $name,
        #[Required, Max(140), Regex('/^[a-z0-9]+(?:-[a-z0-9]+)*$/'), NotIn(['media'])]
        public readonly string $slug,
        #[Nullable, Max(500)]
        public readonly ?string $description,
        #[Nullable, Ulid]
        public readonly ?string $eventId,
        #[Required, Enum(GalleryVisibility::class)]
        public readonly GalleryVisibility $visibility,
        #[Required, Enum(CommentMode::class)]
        public readonly CommentMode $commentMode,
        #[Nullable, Ulid]
        public readonly ?string $coverImageId = null,
    ) {}
}
