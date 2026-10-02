<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\DeleteCatalogueTheme;
use Konventix\Platform\Actions\DuplicateTheme;
use Konventix\Platform\Actions\ExportTheme;
use Konventix\Platform\Actions\UpdateCatalogueTheme;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Data\CatalogueThemeRowData;
use Konventix\Platform\Data\ImportBrandThemeData;
use Konventix\Platform\Data\ThemeCatalogData;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Data\ThemeSummaryData;
use Konventix\Platform\Data\ThemeUsageData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Http\Controllers\Admin\Concerns\ReadsThemeFile;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Theming\ThemeUsage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: the theme catalogue (D-THM-04, ADR-0074). Operator-only
 * and brand-agnostic; every lookup is scoped to catalogue themes, so a
 * brand's own theme is a 404 here and only reachable through its brand.
 * Route middleware already requires the admin host, auth and
 * platform.access-admin.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class ThemeCatalogueAdminController
{
    use ReadsThemeFile;

    public function index(ThemeUsage $usage): Response
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        return Inertia::render('admin/theme-catalogue/Index', [
            'themes' => CatalogueThemeRowData::ofThemes(Theme::query()->catalogue()->orderBy('name')->get(), $usage),
        ]);
    }

    public function create(ThemeUsage $usage): Response
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        return $this->editor(null, ThemeDocumentData::defaults(), null, $usage);
    }

    public function store(Request $request, CatalogueThemeData $data, CreateCatalogueTheme $createCatalogueTheme): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $theme = $createCatalogueTheme->handle($data, $this->userId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme created.')]);

        return to_route('admin.theme-catalogue.edit', $theme->getKey());
    }

    public function edit(string $theme, ThemeUsage $usage): Response
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $row = $this->catalogueTheme($theme);
        $id = (string) $row->getKey();

        return $this->editor(
            ThemeSummaryData::ofTheme($row),
            $row->document,
            new ThemeUsageData($usage->brandsOffering($id), $usage->brandsDefaultingTo($id)),
            $usage,
        );
    }

    public function update(string $theme, CatalogueThemeData $data, UpdateCatalogueTheme $updateCatalogueTheme): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $row = $updateCatalogueTheme->handle($this->catalogueTheme($theme), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme updated.')]);

        return to_route('admin.theme-catalogue.edit', $row->getKey());
    }

    public function duplicate(Request $request, string $theme, DuplicateTheme $duplicateTheme): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $copy = $duplicateTheme->handle($this->catalogueTheme($theme), $this->userId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme duplicated.')]);

        return to_route('admin.theme-catalogue.edit', $copy->getKey());
    }

    public function destroy(string $theme, DeleteCatalogueTheme $deleteCatalogueTheme): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $deleteCatalogueTheme->handle($this->catalogueTheme($theme));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme deleted.')]);

        return to_route('admin.theme-catalogue.index');
    }

    public function export(string $theme, ExportTheme $exportTheme): StreamedResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $row = $this->catalogueTheme($theme);
        $json = $exportTheme->handle($row);

        return response()->streamDownload(
            function () use ($json): void {
                echo $json;
            },
            Str::slug($row->name).'-theme.json',
            ['Content-Type' => 'application/json'],
        );
    }

    /**
     * A theme file becomes a new catalogue theme, named after the file's
     * `name` or "Imported theme". v3, v2 and v1 files are accepted and
     * checked like a save (`ImportBrandThemeData`, `CreateCatalogueTheme`).
     */
    public function import(Request $request, CreateCatalogueTheme $createCatalogueTheme): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $document = $this->readThemeFile($request);

        $data = ImportBrandThemeData::validateAndCreate($document)->toCatalogueThemeData(__('Imported theme'));
        $theme = $createCatalogueTheme->handle($data, $this->userId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme imported.')]);

        return to_route('admin.theme-catalogue.edit', $theme->getKey());
    }

    private function editor(?ThemeSummaryData $theme, ThemeDocumentData $document, ?ThemeUsageData $usageData, ThemeUsage $usage): Response
    {
        return Inertia::render('admin/theme-catalogue/Edit', [
            'theme' => $theme,
            'document' => $document,
            'catalog' => ThemeCatalogData::fromCatalog(),
            'fonts' => ThemeFontData::library($usage),
            'usage' => $usageData,
        ]);
    }

    private function catalogueTheme(string $id): Theme
    {
        return Theme::query()->catalogue()->findOrFail($id);
    }

    private function userId(Request $request): ?string
    {
        return $request->user() === null ? null : (string) $request->user()->getAuthIdentifier();
    }
}
