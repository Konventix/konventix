<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Images to move to another gallery of the same brand.
 */
#[TypeScript]
final class GalleryImageMoveInput extends Data
{
    /**
     * @param  list<string>  $imageIds
     */
    public function __construct(
        public readonly string $targetGalleryId,
        #[LiteralTypeScriptType('string[]')]
        public readonly array $imageIds,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'targetGalleryId' => ['required', 'string', 'ulid'],
            'imageIds' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'imageIds.*' => ['required', 'string', 'ulid', 'distinct'],
        ];
    }
}
