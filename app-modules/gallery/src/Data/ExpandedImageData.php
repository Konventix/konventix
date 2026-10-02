<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Konventix\Platform\Data\Interactions\SubjectInteractionsData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The opened image panel: the image, its neighbours and its interactions.
 */
#[TypeScript]
final class ExpandedImageData extends Data
{
    public function __construct(
        public readonly GalleryImageData $image,
        public readonly int $total,
        public readonly ?string $previousId,
        public readonly ?string $nextId,
        public readonly SubjectInteractionsData $interactions,
    ) {}
}
