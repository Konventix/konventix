<?php

declare(strict_types=1);

namespace Konventix\Platform\Theming;

use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;

/**
 * The brand theme editor's document for a brand the editor proved (step-5
 * Task 9 ruling 5): the brand's own theme row, or — before its first save —
 * the legacy token columns.
 */
final class BrandThemeReader
{
    public function documentFor(Brand $brand): ThemeDocumentData
    {
        return Theme::query()->brandThemeOf((string) $brand->getKey())->first()->document
            ?? ThemeDocumentData::ofLegacyColumns($brand->themeTokens(), $brand->darkThemeTokens());
    }
}
