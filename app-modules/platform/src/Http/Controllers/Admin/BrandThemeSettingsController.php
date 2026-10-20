<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Platform\Actions\ResetBrandThemeChoices;
use Konventix\Platform\Actions\UpdateBrandThemeSettings;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\BrandThemeSettingsData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Queries\ThemedBrandQuery;

/**
 * Operator console: a brand's theme settings (D-THM-06) — for the operator
 * on any brand, for a brand admin on their own (#163): the brand-theme
 * capability, and 404 for a brand outside the console scope.
 */
final class BrandThemeSettingsController
{
    public function update(Request $request, Brand $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $dispatcher->query(ThemedBrandQuery::class)->whereKey($brand->getKey())->firstOrFail();

        // Validated only after the brand check: a data parameter would be
        // validated first, and a sibling brand would answer a validation
        // redirect instead of 404 — an existence oracle (#370).
        $data = BrandThemeSettingsData::validateAndCreate($request->all());

        $dispatcher->dispatch(UpdateBrandThemeSettings::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme settings saved.')]);

        return to_route('admin.brands.theme.edit', $brand);
    }

    public function resetChoices(Request $request, Brand $brand, ActionDispatcher $dispatcher): RedirectResponse
    {
        $brand = $dispatcher->query(ThemedBrandQuery::class)->whereKey($brand->getKey())->firstOrFail();

        $removed = $dispatcher->dispatch(
            ResetBrandThemeChoices::class,
            $brand,
            $request->user() === null ? null : (string) $request->user()->getAuthIdentifier(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme choices reset: :count.', ['count' => $removed])]);

        return to_route('admin.brands.theme.edit', $brand);
    }
}
