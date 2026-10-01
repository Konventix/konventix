<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The brand theme settings dialog's form (D-THM-06). A null default means
 * the brand's own theme.
 */
#[TypeScript]
final class BrandThemeSettingsData extends Data
{
    /**
     * @param  array<int, string>  $offeredThemeIds  Catalogue theme ULIDs, in the order the brand offers them.
     */
    public function __construct(
        public ?string $defaultThemeId,
        public array $offeredThemeIds,
    ) {}

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'defaultThemeId' => ['nullable', 'string', 'size:26'],
            'offeredThemeIds' => ['present', 'array'],
            'offeredThemeIds.*' => ['required', 'string', 'size:26', 'distinct'],
        ];
    }
}
