<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The catalogue editor's save form (ADR-0009, ADR-0074): a name and the
 * same theme fields the brand editor saves. Shape and fonts left out mean
 * today's look (D-THM-01).
 */
#[TypeScript]
final class CatalogueThemeData extends Data
{
    /**
     * @param  array<string, string>  $tokens
     * @param  array<string, string>  $darkTokens
     */
    public function __construct(
        public string $name,
        public array $tokens,
        public array $darkTokens = [],
        public ?ThemeShapeData $shape = null,
        public ?ThemeFontsData $fonts = null,
    ) {}

    public function toDocument(): ThemeDocumentData
    {
        return ThemeDocumentData::ofParts($this->tokens, $this->darkTokens, $this->shape, $this->fonts);
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            ...BrandThemeData::rules(),
        ];
    }
}
