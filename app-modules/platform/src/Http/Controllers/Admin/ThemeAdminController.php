<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\UpdateBrandTheme;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\BrandSummaryData;
use Konventix\Platform\Data\BrandThemeData;
use Konventix\Platform\Data\BrandThemeSettingsViewData;
use Konventix\Platform\Data\ImportBrandThemeData;
use Konventix\Platform\Data\ThemeCatalogData;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Http\Controllers\Admin\Concerns\ReadsThemeFile;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\ThemedBrandQuery;
use Konventix\Platform\Theming\BrandThemeReader;
use Konventix\Platform\Theming\ExportBrandTheme;
use Konventix\Platform\Theming\ThemeUsage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: the brand theme editor (ADR-0008, ADR-0029). Route
 * middleware already requires the admin host, auth and
 * platform.access-admin; the theme-specific capability is checked here.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class ThemeAdminController
{
    use ReadsThemeFile;

    public function edit(Brand $brand, ThemeUsage $usage, ActionDispatcher $dispatcher, BrandThemeReader $themes): Response
    {
        $brand = $this->brand($dispatcher, $brand);

        return Inertia::render('admin/themes/Edit', [
            'brand' => BrandSummaryData::fromModel($brand),
            'document' => $themes->documentFor($brand),
            'catalog' => ThemeCatalogData::fromCatalog(),
            'fonts' => ThemeFontData::library($usage),
            'settings' => BrandThemeSettingsViewData::ofBrand($brand),
        ]);
    }

    public function update(Brand $brand, BrandThemeData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $this->brand($dispatcher, $brand);

        $dispatcher->dispatch(UpdateBrandTheme::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme updated.')]);

        return to_route('admin.brands.theme.edit', $brand);
    }

    /**
     * The theme as a `konventix.brand-theme/v3` file: canonical JSON, so two
     * exports diff cleanly and an import of an export changes nothing. The
     * file carries every catalog token at its effective value plus the
     * reference an author needs, so it is a starting point for a new theme
     * and not only a copy of this brand's.
     */
    public function export(Brand $brand, ExportBrandTheme $exportBrandTheme, ActionDispatcher $dispatcher): StreamedResponse
    {
        $brand = $this->brand($dispatcher, $brand);
        $json = $exportBrandTheme->export($brand);

        return response()->streamDownload(
            function () use ($json): void {
                echo $json;
            },
            $brand->slug.'-theme.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * An uploaded theme file replaces the whole theme (colours, shape, fonts). The file is read and
     * decoded here; its envelope is `ImportBrandThemeData`'s to validate —
     * the v3, v2 and v1 markers are accepted — and the values it claims
     * as the brand's own go through `BrandThemeData` and `UpdateBrandTheme`,
     * so an unknown token name, a bad colour or a failing contrast pair is
     * refused with the same 422 a save gets, and the stored theme stays as it
     * was.
     */
    public function import(Request $request, Brand $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $this->brand($dispatcher, $brand);

        $document = $this->readThemeFile($request);

        $theme = ImportBrandThemeData::validateAndCreate($document)->toThemeData();

        $dispatcher->dispatch(UpdateBrandTheme::class, $brand, $theme);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme imported.')]);

        return to_route('admin.brands.theme.edit', $brand);
    }

    /** The route-bound brand re-found through the console scope (404 out of reach). */
    private function brand(ActionDispatcher $dispatcher, Brand $brand): Brand
    {
        return $dispatcher->query(ThemedBrandQuery::class)->whereKey($brand->getKey())->firstOrFail();
    }
}
