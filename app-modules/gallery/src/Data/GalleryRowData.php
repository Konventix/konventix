<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Gallery\Enums\GalleryState;
use Konventix\Gallery\Enums\GalleryVisibility;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's galleries list. `moving` says some image's files
 * are still being moved to a new visibility's keys.
 */
#[TypeScript]
final class GalleryRowData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $brandName,
        public readonly ?string $eventName,
        public readonly GalleryVisibility $visibility,
        public readonly GalleryState $state,
        public readonly int $imageCount,
        public readonly int $openReports,
        public readonly bool $moving,
    ) {}
}
