<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Theme;

/**
 * A brand's one brand theme, created on first need (plan "Resolved" 6):
 * from the pre-v3 columns, named after the brand, and made the brand's
 * default when it has none. Called by `themes:backfill` on every deploy and
 * by the first save of the theme or of the theme settings.
 *
 * The brand row is locked for the duration, so two first saves at once
 * create one theme, not a unique-index violation.
 */
final class EnsureBrandTheme
{
    public function __construct(private readonly CompileThemeStylesheet $compile) {}

    public function handle(Brand $brand): Theme
    {
        $theme = DB::transaction(function () use ($brand): Theme {
            $locked = Brand::query()->whereKey($brand->getKey())->lockForUpdate()->firstOrFail();
            $theme = Theme::query()->brandThemeOf((string) $locked->getKey())->first();

            if ($theme === null) {
                $theme = new Theme([
                    'name' => mb_substr($locked->name, 0, 80),
                    'document' => ThemeDocumentData::ofLegacyColumns($locked->themeTokens(), $locked->darkThemeTokens()),
                ]);
                $theme->scope = Theme::SCOPE_BRAND;
                $theme->brand_id = (string) $locked->getKey();
                $theme->save();
            }

            if ($locked->default_theme_id === null) {
                $locked->forceFill(['default_theme_id' => $theme->getKey()])->save();
            }

            return $this->compile->handle($theme);
        });

        $brand->refresh();

        return $theme;
    }
}
