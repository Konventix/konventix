<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Illuminate\Http\UploadedFile;
use Spatie\LaravelData\Data;

/**
 * The font list's upload form (D-THM-03). No TypeScript type: the page
 * builds a multipart form and never receives one back. The file's content
 * — WOFF2 or not — is `StoreThemeFont`'s check, not a MIME guess.
 */
final class ThemeFontUploadData extends Data
{
    /** @var list<int> */
    public const array WEIGHTS = [100, 200, 300, 400, 500, 600, 700, 800, 900];

    /**
     * @param  array<int, int|string>  $weights
     * @param  array<int, string>  $styles
     */
    public function __construct(
        public UploadedFile $file,
        public string $displayName,
        public string $family,
        public array $weights,
        public array $styles,
    ) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            // 2 MB holds any sane WOFF2 face.
            'file' => ['required', 'file', 'max:2048'],
            ...ThemeFontUpdateData::rules(),
        ];
    }
}
