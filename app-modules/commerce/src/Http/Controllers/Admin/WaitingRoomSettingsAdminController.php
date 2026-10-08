<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Commerce\Actions\UpdateWaitingRoomSettings;
use Konventix\Commerce\Data\WaitingRoomSettingsData;
use Konventix\Commerce\Queries\WaitingRoomSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;

/**
 * Operator console: a brand's waiting-room settings (ADR-0047 point 5),
 * reached only from the brand edit page's own Waiting room card — see
 * `CommerceServiceProvider::registerBrandFeatures()`. Route middleware
 * already requires the admin host, auth and `platform.access-admin`.
 *
 * Dispatcher-only (ADR-0015, spec §3.1): the capability is asked first
 * through `WaitingRoomSettingsQuery` (403 before 404), then
 * `UpdateWaitingRoomSettings` is dispatched; the dispatcher's brand guard
 * answers 404 for a brand outside the console scope. The capability is
 * `commerce.manage-products` — the one `CommerceWaitingRoomGate::guard()`
 * checks for the operator bypass — until Task 9.
 */
final class WaitingRoomSettingsAdminController
{
    public function update(Brand $brand, WaitingRoomSettingsData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        // The empty brand list reads nothing; the call *is* the capability check.
        $dispatcher->query(WaitingRoomSettingsQuery::class, []);

        $dispatcher->dispatch(UpdateWaitingRoomSettings::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Waiting room settings saved.')]);

        return to_route('admin.brands.edit', $brand);
    }
}
