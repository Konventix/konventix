<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Konventix\Platform\Data\BrandThemeExportData;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ThemeCanonicalJson;

/**
 * A catalogue theme as a `konventix.brand-theme/v3` file — the same
 * canonical document a brand's export is, named instead of attributed to a
 * brand, so it imports into a brand or back into a catalogue.
 */
final class ExportTheme
{
    public function handle(Theme $theme): string
    {
        return ThemeCanonicalJson::encode(BrandThemeExportData::ofDocument($theme->document, name: $theme->name, brandSlug: null));
    }
}
