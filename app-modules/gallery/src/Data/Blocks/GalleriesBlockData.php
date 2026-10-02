<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data\Blocks;

use Closure;
use Spatie\LaravelData\Attributes\Validation\ArrayType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Present;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Stored payload of the "Galleries" block (#412): either a picked, ordered
 * list of gallery ULIDs, or the latest 1-12 galleries, optionally of one
 * event. What a viewer may see is decided when the block resolves, never
 * here (D-GAL-08).
 */
#[TypeScript]
final class GalleriesBlockData extends Data
{
    /**
     * @param  'pick'|'latest'  $mode
     * @param  list<string>  $galleryIds
     */
    public function __construct(
        #[LiteralTypeScriptType("'pick' | 'latest'")]
        public readonly string $mode = 'latest',
        #[Present, ArrayType, Max(24)]
        #[LiteralTypeScriptType('string[]')]
        public readonly array $galleryIds = [],
        public readonly int $latest = 3,
        #[Nullable]
        public readonly ?string $eventId = null,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'mode' => ['required', 'string', 'in:pick,latest'],
            'galleryIds' => ['present', 'array', 'max:24', static fn (string $attribute, mixed $value, Closure $fail) => is_array($value) && ! array_is_list($value)
                ? $fail(__('The galleries must be a list.'))
                : null],
            'galleryIds.*' => ['required', 'string', 'ulid', 'distinct'],
            'latest' => ['required', 'integer', 'min:1', 'max:12'],
            'eventId' => ['nullable', 'string', 'ulid'],
        ];
    }
}
