<?php

declare(strict_types=1);

namespace Konventix\Gallery\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The caption and alt text of one image. Both keys must be present, so a body
 * that forgot one cannot read as "clear it"; null or empty clears it
 * (`UpdateGalleryImage`).
 */
#[TypeScript]
final class GalleryImageCaptionInput extends Data
{
    public function __construct(
        public readonly ?string $caption,
        public readonly ?string $altText,
    ) {}

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'caption' => ['present', 'nullable', 'string', 'max:300'],
            'altText' => ['present', 'nullable', 'string', 'max:255'],
        ];
    }
}
