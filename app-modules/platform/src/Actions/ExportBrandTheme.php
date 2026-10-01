<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Konventix\Platform\Data\BrandThemeExportData;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeCanonicalJson;

/**
 * A brand's theme as canonical JSON (ADR-0008, ADR-0074) — the console
 * download hands out exactly this string. The brand theme's v3 document
 * when it has one; a brand the backfill has not reached yet exports its
 * pre-v3 columns with the platform shape, which is what it renders.
 */
final class ExportBrandTheme
{
    public function handle(Brand $brand): string
    {
        $document = Theme::query()->brandThemeOf((string) $brand->getKey())->first()->document
            ?? ThemeDocumentData::ofLegacyColumns($brand->themeTokens(), $brand->darkThemeTokens());

        return ThemeCanonicalJson::encode(BrandThemeExportData::ofDocument($document, name: null, brandSlug: $brand->slug));
    }
}
