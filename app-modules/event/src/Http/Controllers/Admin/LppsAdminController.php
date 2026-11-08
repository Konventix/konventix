<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Konventix\Event\Actions\SaveEventLanDetails;
use Konventix\Event\Actions\SaveLppsBrandSettings;
use Konventix\Event\Data\LanDetailsData;
use Konventix\Event\Data\LppsBrandSettingsData;
use Konventix\Event\Queries\EditableEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Operator console: the two places a brand and its events are set up for the
 * LAN Party Publishing Standard (D-PUB-01, D-PUB-02, #757) — the brand's
 * switch and community links (a card on the brand edit page,
 * `EventServiceProvider::registerBrandSettingsCards()`) and an event's LAN
 * details with its "not listed" switch (a card on the event edit page).
 *
 * Dispatcher-only (ADR-0015): the Data object is validated first, the
 * dispatcher then answers 404 for a brand or event outside the console scope,
 * 403 without the right. Saving goes `back()` to the page that sent the form.
 */
final class LppsAdminController
{
    public function updateBrand(Brand $brand, LppsBrandSettingsData $data, ActionDispatcher $dispatcher): RedirectResponse
    {
        $dispatcher->dispatch(SaveLppsBrandSettings::class, $brand, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('LAN directory settings saved.')]);

        return back();
    }

    public function updateEvent(string $event, LanDetailsData $data, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(EditableEventQuery::class, $scope->brandIds())->whereKey($event)->firstOrFail();

        $dispatcher->dispatch(SaveEventLanDetails::class, $model, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('LAN details saved.')]);

        return back();
    }
}
