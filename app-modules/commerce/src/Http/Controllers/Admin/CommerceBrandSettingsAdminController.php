<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Commerce\Actions\UpdateCommerceBrandSettings;
use Konventix\Commerce\Data\CommerceBrandSettingsData;
use Konventix\Commerce\Queries\CommerceBrandSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;

/**
 * Operator console: a brand's Commerce settings (ADR-0057 point 4) — today
 * the repayment window a reversed payment gets. Rendered as a card on the
 * brand edit page (#434, `CommerceServiceProvider::registerBrandSettingsCards()`),
 * where brand people work; the route middleware already requires the admin
 * host, auth and `platform.access-admin`.
 *
 * Dispatcher-only (ADR-0015, spec §3.1): the capability is asked first
 * through `CommerceBrandSettingsQuery` (403 before 404), then
 * `UpdateCommerceBrandSettings` is dispatched; the dispatcher's brand guard
 * answers 404 for a brand outside the console scope. Deciding how long a
 * chargeback may go unpaid is treasury policy, not day-to-day shop work —
 * the capability is `commerce.manage-brand-settings`, brand policy a brand
 * role may hold, unlike the settlement page's operator-only
 * `commerce.manage-settlement-account`. Saving goes `back()` to the page
 * that sent the form.
 */
final class CommerceBrandSettingsAdminController
{
    public function update(Brand $brand, CommerceBrandSettingsData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        // The Query carries the capability, so a person without it is told
        // 403 before the brand guard can say 404; the builder is not run.
        $dispatcher->query(CommerceBrandSettingsQuery::class, [(string) $brand->getKey()]);

        $dispatcher->dispatch(UpdateCommerceBrandSettings::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Commerce settings saved.')]);

        return back();
    }
}
