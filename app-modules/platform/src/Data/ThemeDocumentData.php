<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Theming\ContrastRatio;
use Konventix\Platform\Theming\TokenCatalog;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A theme as `themes.document` stores it (ADR-0074, D-THM-01): the colour
 * overrides of both schemes — overrides only, a token that is not named
 * follows the platform default — plus the complete shape and the fonts.
 *
 * Helpers are named `of*`, never `from*`: laravel-data treats any public
 * static `from*` as a magic creator and would route the Eloquent cast
 * through it (.ai/rules/data.md).
 */
#[TypeScript]
final class ThemeDocumentData extends Data
{
    public const string FORMAT = 'konventix.brand-theme/v3';

    /**
     * @param  array<string, string>  $tokens  Light overrides: raw token name (no leading `--`) => CSS colour.
     * @param  array<string, string>  $darkTokens  The same, for `.dark`.
     */
    public function __construct(
        public string $format,
        public array $tokens,
        public array $darkTokens,
        public ThemeShapeData $shape,
        public ThemeFontsData $fonts,
    ) {}

    public static function defaults(): self
    {
        return new self(self::FORMAT, [], [], ThemeShapeData::defaults(), new ThemeFontsData);
    }

    /**
     * A form's or a file's parts, with today's look for whatever a v1/v2
     * source does not carry (D-THM-01).
     *
     * @param  array<string, string>  $tokens
     * @param  array<string, string>  $darkTokens
     */
    public static function ofParts(array $tokens, array $darkTokens, ?ThemeShapeData $shape, ?ThemeFontsData $fonts): self
    {
        return new self(self::FORMAT, $tokens, $darkTokens, $shape ?? ThemeShapeData::defaults(), $fonts ?? new ThemeFontsData);
    }

    /**
     * A brand's pre-v3 theme (`brands.theme_tokens`, `theme_tokens_dark`).
     * Only catalogue names with values that read as colours survive — what
     * the old root template refused to inject stays out of the file too.
     *
     * @param  array<mixed>  $tokens
     * @param  array<mixed>  $darkTokens
     */
    public static function ofLegacyColumns(array $tokens, array $darkTokens): self
    {
        return self::ofParts(self::colours($tokens), self::colours($darkTokens), null, null);
    }

    /**
     * @param  array<mixed>  $tokens
     * @return array<string, string>
     */
    private static function colours(array $tokens): array
    {
        $kept = [];

        foreach (TokenCatalog::names() as $name) {
            $value = $tokens[$name] ?? null;

            if (is_string($value) && ContrastRatio::isColor($value)) {
                $kept[$name] = $value;
            }
        }

        return $kept;
    }
}
