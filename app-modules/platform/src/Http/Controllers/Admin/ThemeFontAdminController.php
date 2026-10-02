<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\DeleteThemeFont;
use Konventix\Platform\Actions\StoreThemeFont;
use Konventix\Platform\Actions\UpdateThemeFont;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Data\ThemeFontUpdateData;
use Konventix\Platform\Data\ThemeFontUploadData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Theming\ThemeUsage;

/**
 * Operator console: the font list (D-THM-03, ADR-0074). Brand-agnostic — a
 * font is offered to every brand — and operator-only: the capability
 * cannot be granted on a brand role (#163). Route middleware already
 * requires the admin host, auth and platform.access-admin.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
final class ThemeFontAdminController
{
    public function index(ThemeUsage $usage): Response
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        return Inertia::render('admin/theme-fonts/Index', [
            'fonts' => ThemeFontData::library($usage),
        ]);
    }

    public function store(Request $request, ThemeFontUploadData $data, StoreThemeFont $storeThemeFont): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $storeThemeFont->handle($data, $request->user() === null ? null : (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Font uploaded.')]);

        return to_route('admin.theme-fonts.index');
    }

    public function update(string $font, ThemeFontUpdateData $data, UpdateThemeFont $updateThemeFont): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $updateThemeFont->handle(ThemeFont::query()->findOrFail($font), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Font saved.')]);

        return to_route('admin.theme-fonts.index');
    }

    public function destroy(string $font, DeleteThemeFont $deleteThemeFont): RedirectResponse
    {
        Gate::authorize(Permission::ManageThemeCatalogue->value);

        $deleteThemeFont->handle(ThemeFont::query()->findOrFail($font));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Font deleted.')]);

        return to_route('admin.theme-fonts.index');
    }
}
