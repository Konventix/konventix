<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Konventix\Platform\Actions\CreateCatalogueTheme;
use Konventix\Platform\Actions\DeleteCatalogueTheme;
use Konventix\Platform\Actions\DuplicateTheme;
use Konventix\Platform\Actions\UpdateCatalogueTheme;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformCatalogueThemeData;
use Konventix\Platform\Data\CatalogueThemeData;
use Konventix\Platform\Data\CatalogueThemeRowData;
use Konventix\Platform\Data\ImportBrandThemeData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Http\Controllers\Admin\Concerns\ReadsThemeFile;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Queries\CatalogueThemesQuery;
use Konventix\Platform\Theming\ExportTheme;
use Konventix\Platform\Theming\ThemeCanonicalJson;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * The operator's theme catalogue through the token API (#741): the console's
 * catalogue (`Admin\ThemeCatalogueAdminController`) over the same Query and
 * Actions (`platform.manage-theme-catalogue`, operator-only). Every lookup is
 * scoped to catalogue themes, so a brand's own theme is a 404 here. The
 * documents are checked as a save is checked. A token holds no user, so the
 * Actions are handed none (a created theme records no author). Importing a
 * file is API only.
 */
final class ThemeCatalogueApiController
{
    use ReadsThemeFile;

    #[Endpoint(summary: 'List the catalogue themes by name with how many brands offer each and default to it')]
    #[Returns(list: true, data: CatalogueThemeRowData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $page = $dispatcher->query(CatalogueThemesQuery::class)->orderBy('name')->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 100)));

        return ListEnvelope::from($page, fn (Theme $theme): array => CatalogueThemeRowData::ofThemes([$theme], $usage)[0]->toArray());
    }

    #[Endpoint(summary: 'Create a catalogue theme; refused with 422 for an unknown token, a bad colour or a failing contrast pair', errors: ['validation_failed'], request: CatalogueThemeData::class)]
    #[Returns(data: PlatformCatalogueThemeData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $data = CatalogueThemeData::validateAndCreate($request->all());

        $theme = $dispatcher->dispatch(CreateCatalogueTheme::class, $data, null);

        return response()->json(['data' => PlatformCatalogueThemeData::ofTheme($theme, $usage)->toArray()], 201);
    }

    #[Endpoint(summary: 'Create a catalogue theme from an exported theme file, named after the file or "Imported theme" (konventix.brand-theme v1 to v3, up to 256 KB)', errors: ['validation_failed'], multipart: ['file' => 'file!'])]
    #[Returns(data: PlatformCatalogueThemeData::class, status: 201)]
    public function import(Request $request, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $dispatcher->query(CatalogueThemesQuery::class);

        $data = ImportBrandThemeData::validateAndCreate($this->readThemeFile($request))->toCatalogueThemeData(__('Imported theme'));
        $theme = $dispatcher->dispatch(CreateCatalogueTheme::class, $data, null);

        return response()->json(['data' => PlatformCatalogueThemeData::ofTheme($theme, $usage)->toArray()], 201);
    }

    #[Endpoint(summary: 'Replace a catalogue theme\'s name and document', errors: ['validation_failed', 'not_found'], request: CatalogueThemeData::class)]
    #[Returns(data: PlatformCatalogueThemeData::class)]
    public function update(Request $request, string $theme, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $row = $this->theme($dispatcher, $theme);
        $data = CatalogueThemeData::validateAndCreate($request->all());

        return response()->json(['data' => PlatformCatalogueThemeData::ofTheme($dispatcher->dispatch(UpdateCatalogueTheme::class, $row, $data), $usage)->toArray()]);
    }

    #[Endpoint(summary: 'Copy a catalogue theme under the name "Copy of ..."', errors: ['not_found'])]
    #[Returns(data: PlatformCatalogueThemeData::class, status: 201)]
    public function duplicate(string $theme, ActionDispatcher $dispatcher, ThemeUsage $usage): JsonResponse
    {
        $copy = $dispatcher->dispatch(DuplicateTheme::class, $this->theme($dispatcher, $theme), null);

        return response()->json(['data' => PlatformCatalogueThemeData::ofTheme($copy, $usage)->toArray()], 201);
    }

    #[Endpoint(summary: 'Delete a catalogue theme; refused with 422 while a brand offers it or defaults to it', errors: ['validation_failed', 'not_found'], noContent: true)]
    public function destroy(string $theme, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->dispatch(DeleteCatalogueTheme::class, $this->theme($dispatcher, $theme));

        return response()->noContent();
    }

    #[Endpoint(summary: 'Export a catalogue theme as the konventix.brand-theme document: every catalog token at its effective value, with the authoring reference', errors: ['not_found'])]
    #[Returns]
    public function export(string $theme, ActionDispatcher $dispatcher, ExportTheme $export): JsonResponse
    {
        return response()->json(['data' => ThemeCanonicalJson::decode($export->export($this->theme($dispatcher, $theme)))]);
    }

    private function theme(ActionDispatcher $dispatcher, string $id): Theme
    {
        return $dispatcher->query(CatalogueThemesQuery::class)->findOrFail($id);
    }
}
