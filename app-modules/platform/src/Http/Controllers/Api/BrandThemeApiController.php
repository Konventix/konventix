<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Konventix\Platform\Actions\ResetBrandThemeChoices;
use Konventix\Platform\Actions\UpdateBrandTheme;
use Konventix\Platform\Actions\UpdateBrandThemeSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\Api\PlatformBrandThemeData;
use Konventix\Platform\Data\Api\PlatformThemeResetData;
use Konventix\Platform\Data\BrandThemeData;
use Konventix\Platform\Data\BrandThemeSettingsData;
use Konventix\Platform\Data\ImportBrandThemeData;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Controllers\Admin\Concerns\ReadsThemeFile;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Queries\ThemedBrandQuery;
use Konventix\Platform\Theming\BrandThemeReader;
use Konventix\Platform\Theming\ExportBrandTheme;
use Konventix\Platform\Theming\ThemeCanonicalJson;

/**
 * A brand's theme through the token API (#741): the console's theme editor
 * (`Admin\ThemeAdminController`, `Admin\BrandThemeSettingsController`) over the
 * same Query and Actions (`platform.manage-brand-theme`, a brand in reach).
 * The document is checked as a save is checked: a token name the catalog does
 * not know, a bad colour or a failing contrast pair is a 422 and the stored
 * theme stays as it was. A token holds no user, so the Actions are handed none;
 * the audit entry names the token. Importing a file is API only (a file is a
 * binary part, which a tool call does not carry).
 */
final class BrandThemeApiController
{
    use ReadsThemeFile;

    #[Endpoint(summary: 'Show a brand\'s theme: the document (colours, shape, fonts) and its theme settings', errors: ['not_found'])]
    #[Returns(data: PlatformBrandThemeData::class)]
    public function show(Request $request, ActionDispatcher $dispatcher, BrandThemeReader $themes): JsonResponse
    {
        return $this->answer($this->brand($request, $dispatcher), $themes);
    }

    #[Endpoint(summary: 'Replace a brand\'s theme document; refused with 422 for an unknown token, a bad colour or a failing contrast pair', errors: ['validation_failed', 'not_found'], request: BrandThemeData::class)]
    #[Returns(data: PlatformBrandThemeData::class)]
    public function update(Request $request, ActionDispatcher $dispatcher, BrandThemeReader $themes): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);
        $data = BrandThemeData::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandTheme::class, $brand, $data);

        return $this->answer($brand->refresh(), $themes);
    }

    #[Endpoint(summary: 'Replace a brand\'s whole theme from an exported theme file (konventix.brand-theme v1 to v3, up to 256 KB)', errors: ['validation_failed', 'not_found'], multipart: ['file' => 'file!'])]
    #[Returns(data: PlatformBrandThemeData::class)]
    public function import(Request $request, ActionDispatcher $dispatcher, BrandThemeReader $themes): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);

        $theme = ImportBrandThemeData::validateAndCreate($this->readThemeFile($request))->toThemeData();

        $dispatcher->dispatch(UpdateBrandTheme::class, $brand, $theme);

        return $this->answer($brand->refresh(), $themes);
    }

    #[Endpoint(summary: 'Export a brand\'s theme as the konventix.brand-theme document: every catalog token at its effective value, with the authoring reference', errors: ['not_found'])]
    #[Returns]
    public function export(Request $request, ActionDispatcher $dispatcher, ExportBrandTheme $export): JsonResponse
    {
        return response()->json(['data' => ThemeCanonicalJson::decode($export->export($this->brand($request, $dispatcher)))]);
    }

    #[Endpoint(summary: 'Set which catalogue themes a brand offers and which one is its default', errors: ['validation_failed', 'not_found'], request: BrandThemeSettingsData::class)]
    #[Returns(data: PlatformBrandThemeData::class)]
    public function settings(Request $request, ActionDispatcher $dispatcher, BrandThemeReader $themes): JsonResponse
    {
        $brand = $this->brand($request, $dispatcher);
        // Validated only after the brand check, as in the console: a sibling brand must not answer a validation error.
        $data = BrandThemeSettingsData::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandThemeSettings::class, $brand, $data);

        return $this->answer($brand->refresh(), $themes);
    }

    #[Endpoint(summary: 'Forget the theme each visitor chose on a brand, so everybody follows the brand default again', errors: ['not_found'])]
    #[Returns(data: PlatformThemeResetData::class)]
    public function resetChoices(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $removed = $dispatcher->dispatch(ResetBrandThemeChoices::class, $this->brand($request, $dispatcher), null);

        return response()->json(['data' => (new PlatformThemeResetData($removed))->toArray()]);
    }

    /** The brand of the path, re-found through the console scope (404 out of reach). */
    private function brand(Request $request, ActionDispatcher $dispatcher): Brand
    {
        return $dispatcher->query(ThemedBrandQuery::class)->whereKey($request->attributes->get('brand')->getKey())->firstOrFail();
    }

    private function answer(Brand $brand, BrandThemeReader $themes): JsonResponse
    {
        return response()->json(['data' => PlatformBrandThemeData::ofBrand($brand, $themes)->toArray()]);
    }
}
