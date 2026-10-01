<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;

/**
 * The colours a server-rendered output wears (D-THM-10): mails today, any
 * later PDF or image that reads brand colours tomorrow. Always the brand's
 * default theme — never a member's choice, which only a browser knows.
 * A brand not reached by `themes:backfill` yet answers its pre-v3 columns.
 * Stateless; resolve it where it is needed.
 */
final class BrandDefaultTheme
{
    /**
     * @return array<string, string> every catalogue token at its effective light value
     */
    public function lightTokens(string $brandId): array
    {
        $brand = Brand::query()->find($brandId);

        if ($brand === null) {
            return TokenCatalog::lightDefaults();
        }

        $theme = $brand->default_theme_id === null ? null : Theme::query()->find($brand->default_theme_id);
        $theme ??= Theme::query()->brandThemeOf($brandId)->first();

        $overrides = $theme?->document->tokens
            ?? ThemeDocumentData::ofLegacyColumns($brand->themeTokens(), $brand->darkThemeTokens())->tokens;

        return array_merge(TokenCatalog::lightDefaults(), $overrides);
    }
}
