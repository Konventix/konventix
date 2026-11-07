<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A set of images of one gallery for a reorder or a removal, as the console
 * sends it (1 to 500 ULIDs, no repeats). That each one belongs to the gallery
 * is the Action's check.
 */
#[TypeScript]
final class GalleryImageIdsInput extends Data
{
    /**
     * @param  list<string>  $imageIds
     */
    public function __construct(
        #[LiteralTypeScriptType('string[]')]
        public readonly array $imageIds,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'imageIds' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'imageIds.*' => ['required', 'string', 'ulid', 'distinct'],
        ];
    }
}
