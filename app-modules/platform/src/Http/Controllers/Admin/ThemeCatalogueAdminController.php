<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\DeleteCatalogueTheme;
use Konventix\Platform\Actions\DuplicateTheme;
use Konventix\Platform\Actions\UpdateCatalogueTheme;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Data\CatalogueThemeRowData;
use Konventix\Platform\Data\ImportBrandThemeData;
use Konventix\Platform\Data\ThemeCatalogData;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Data\ThemeSummaryData;
use Konventix\Platform\Data\ThemeUsageData;
use Konventix\Platform\Http\Controllers\Admin\Concerns\ReadsThemeFile;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\CatalogueThemesQuery;
use Konventix\Platform\Theming\ExportTheme;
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

    public function index(ThemeUsage $usage, ActionDispatcher $dispatcher): Response
    {
        return Inertia::render('admin/theme-catalogue/Index', [
            'themes' => CatalogueThemeRowData::ofThemes($dispatcher->query(CatalogueThemesQuery::class)->orderBy('name')->get(), $usage),
        ]);
    }

    public function create(ThemeUsage $usage, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->query(CatalogueThemesQuery::class);

        return $this->editor(null, ThemeDocumentData::defaults(), null, $usage);
    }

    public function store(Request $request, CatalogueThemeData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $theme = $dispatcher->dispatch(CreateCatalogueTheme::class, $data, $this->userId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme created.')]);

        return to_route('admin.theme-catalogue.edit', $theme->getKey());
    }

    public function edit(string $theme, ThemeUsage $usage, ActionDispatcher $dispatcher): Response
    {
        $row = $this->catalogueTheme($dispatcher, $theme);
        $id = (string) $row->getKey();

        return $this->editor(
            ThemeSummaryData::ofTheme($row),
            $row->document,
            new ThemeUsageData($usage->brandsOffering($id), $usage->brandsDefaultingTo($id)),
            $usage,
        );
    }

    public function update(string $theme, CatalogueThemeData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $row = $dispatcher->dispatch(UpdateCatalogueTheme::class, $this->catalogueTheme($dispatcher, $theme), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme updated.')]);

        return to_route('admin.theme-catalogue.edit', $row->getKey());
    }

    public function duplicate(Request $request, string $theme, ActionDispatcher $dispatcher): RedirectResponse
    {
        $copy = $dispatcher->dispatch(DuplicateTheme::class, $this->catalogueTheme($dispatcher, $theme), $this->userId($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme duplicated.')]);

        return to_route('admin.theme-catalogue.edit', $copy->getKey());
    }

    public function destroy(string $theme, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(DeleteCatalogueTheme::class, $this->catalogueTheme($dispatcher, $theme));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme deleted.')]);

        return to_route('admin.theme-catalogue.index');
    }

    public function export(string $theme, ExportTheme $exportTheme, ActionDispatcher $dispatcher): StreamedResponse
    {
        $row = $this->catalogueTheme($dispatcher, $theme);
        $json = $exportTheme->export($row);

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
    public function import(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->query(CatalogueThemesQuery::class);

        $document = $this->readThemeFile($request);

        $data = ImportBrandThemeData::validateAndCreate($document)->toCatalogueThemeData(__('Imported theme'));
        $theme = $dispatcher->dispatch(CreateCatalogueTheme::class, $data, $this->userId($request));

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

    private function catalogueTheme(ActionDispatcher $dispatcher, string $id): Theme
    {
        return $dispatcher->query(CatalogueThemesQuery::class)->findOrFail($id);
    }

    private function userId(Request $request): ?string
    {
        return $request->user() === null ? null : (string) $request->user()->getAuthIdentifier();
    }
}
