<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The member's theme choice form (D-THM-07). Null means "the brand's
 * default" — the stored choice is removed.
 */
#[TypeScript]
final class ThemeChoiceInput extends Data
{
    public function __construct(
        public ?string $themeId,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'themeId' => ['nullable', 'string', 'size:26'],
        ];
    }
}
