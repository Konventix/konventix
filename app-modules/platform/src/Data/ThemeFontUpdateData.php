<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Illuminate\Validation\Rule;
use Konventix\Platform\Theming\ThemeStylesheet;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A font's metadata (D-THM-03): what the console calls it, the CSS family
 * themes name — restricted to characters that cannot break out of a
 * stylesheet (`ThemeStylesheet::FAMILY_PATTERN`) — and the weights and
 * styles the file covers.
 */
#[TypeScript]
final class ThemeFontUpdateData extends Data
{
    /**
     * @param  array<int, int|string>  $weights
     * @param  array<int, string>  $styles
     */
    public function __construct(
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
            'displayName' => ['required', 'string', 'max:80'],
            'family' => ['required', 'string', 'max:64', 'regex:'.ThemeStylesheet::FAMILY_PATTERN],
            'weights' => ['required', 'array', 'min:1'],
            'weights.*' => ['required', Rule::in(ThemeFontUploadData::WEIGHTS)],
            'styles' => ['required', 'array', 'min:1'],
            'styles.*' => ['required', 'string', Rule::in(['normal', 'italic'])],
        ];
    }
}
