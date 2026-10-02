<?php

declare(strict_types=1);

namespace Konventix\Platform\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Konventix\Platform\Actions\ResetBrandThemeChoices;
use Konventix\Platform\Actions\UpdateBrandThemeSettings;
use Konventix\Platform\Data\BrandThemeSettingsData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Http\Controllers\Admin\Concerns\EnsuresBrandVisible;
use Konventix\Platform\Models\Brand;

/**
 * Operator console: a brand's theme settings (D-THM-06) — for the operator
 * on any brand, for a brand admin on their own (#163): the brand-theme
 * capability, and 404 for a brand outside the console scope.
 */
final class BrandThemeSettingsController
{
    use EnsuresBrandVisible;

    public function update(Request $request, Brand $brand, UpdateBrandThemeSettings $updateBrandThemeSettings): RedirectResponse
    {
        Gate::authorize(Permission::ManageBrandTheme->value);
        $this->ensureBrandVisible($brand);

        // Validated only after the brand check: a data parameter would be
        // validated first, and a sibling brand would answer a validation
        // redirect instead of 404 — an existence oracle (#370).
        $data = BrandThemeSettingsData::validateAndCreate($request->all());

        $updateBrandThemeSettings->handle($brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme settings saved.')]);

        return to_route('admin.brands.theme.edit', $brand);
    }

    public function resetChoices(Request $request, Brand $brand, ResetBrandThemeChoices $resetBrandThemeChoices): RedirectResponse
    {
        Gate::authorize(Permission::ManageBrandTheme->value);
        $this->ensureBrandVisible($brand);

        $removed = $resetBrandThemeChoices->handle(
            $brand,
            $request->user() === null ? null : (string) $request->user()->getAuthIdentifier(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Theme choices reset: :count.', ['count' => $removed])]);

        return to_route('admin.brands.theme.edit', $brand);
    }
}
