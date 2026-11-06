<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Event\Actions\SaveEventHubLayout;
use Konventix\Event\Data\HubCatalogueEntryData;
use Konventix\Event\Data\UpdateHubLayoutData;
use Konventix\Event\Queries\EditableEventQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Hub\HubCatalogue;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the live hub's composition for one event (design §6,
 * ADR-0029). The page lists every card and link Platform's registry knows,
 * read through Platform's `HubCatalogue` — Event calls the host module's
 * public service, never the reverse (ADR-0004), the same way it registers
 * navigation. The layout is handed to the page exactly as stored; the page
 * seeds its form by appending catalogue entries the layout has not met
 * yet, and Platform does the same merge at render time.
 *
 * ADR-0015 (step 3 addendum §3.2): the event is found through
 * `EditableEventQuery` (`event.update-event`, console scope) with its layout
 * as a relation of the row, loaded outside `BrandScope` because the admin
 * host hardens the scope to nothing (ADR-0029); the save is dispatched.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
class EventHubLayoutController
{
    public function edit(string $event, HubCatalogue $catalogue, ConsoleScope $scope, ActionDispatcher $dispatcher): Response
    {
        $model = $dispatcher
            ->query(EditableEventQuery::class, $scope->brandIds(), ['hubLayout'])
            ->whereKey($event)
            ->firstOrFail();
        $layout = $model->hubLayout;

        return Inertia::render('admin/events/Hub', [
            'event' => ['id' => $model->id, 'name' => $model->name],
            'catalogue' => HubCatalogueEntryData::ofEntries($catalogue->entries()),
            'layout' => $layout === null
                ? ['cards' => [], 'hubReplacesHome' => false]
                : ['cards' => $layout->cards, 'hubReplacesHome' => $layout->hub_replaces_home],
        ]);
    }

    public function update(Request $request, string $event, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $model = $dispatcher->query(EditableEventQuery::class, $scope->brandIds())->whereKey($event)->firstOrFail();

        $dispatcher->dispatch(SaveEventHubLayout::class, $model, UpdateHubLayoutData::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Live hub saved.')]);

        return to_route('admin.events.hub.edit', $model->id);
    }
}
