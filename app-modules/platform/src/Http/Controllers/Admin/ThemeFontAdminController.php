<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Platform\Actions\DeleteThemeFont;
use Konventix\Platform\Actions\StoreThemeFont;
use Konventix\Platform\Actions\UpdateThemeFont;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\ThemeFontData;
use Konventix\Platform\Data\ThemeFontUpdateData;
use Konventix\Platform\Data\ThemeFontUploadData;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Queries\ThemeFontsQuery;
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
    public function index(ThemeUsage $usage, ActionDispatcher $dispatcher): Response
    {
        $dispatcher->query(ThemeFontsQuery::class);

        return Inertia::render('admin/theme-fonts/Index', [
            'fonts' => ThemeFontData::library($usage),
        ]);
    }

    public function store(Request $request, ThemeFontUploadData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(StoreThemeFont::class, $data, $request->user() === null ? null : (string) $request->user()->getAuthIdentifier());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Font uploaded.')]);

        return to_route('admin.theme-fonts.index');
    }

    public function update(string $font, ThemeFontUpdateData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(UpdateThemeFont::class, $dispatcher->query(ThemeFontsQuery::class)->findOrFail($font), $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Font saved.')]);

        return to_route('admin.theme-fonts.index');
    }

    public function destroy(string $font, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(DeleteThemeFont::class, $dispatcher->query(ThemeFontsQuery::class)->findOrFail($font));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Font deleted.')]);

        return to_route('admin.theme-fonts.index');
    }
}
