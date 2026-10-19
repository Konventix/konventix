<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Konventix\Event\Actions\AssignVenue;
use Konventix\Event\Actions\UnassignVenue;
use Konventix\Event\Models\Event;
use Konventix\Event\Models\Venue;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Event\Queries\VenuesAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;

/**
 * Operator console: attach/detach venues on an event (D-EVT-15). Both rows
 * are found through their view Queries (`EventsAdminQuery`,
 * `VenuesAdminQuery`; ADR-0015 R19), then the Action is dispatched; the
 * same-brand invariant, which this controller used to check, lives in
 * `AssignVenue`.
 */
class EventVenueController
{
    public function store(Request $request, string $event, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate([
            'venue_id' => ['required', 'ulid', 'exists:venues,id'],
            'is_primary' => ['boolean'],
        ]);

        [$eventModel, $venueModel] = $this->resolvePair($event, $validated['venue_id'], $scope, $dispatcher);

        $dispatcher->dispatch(AssignVenue::class, $eventModel, $venueModel, (bool) ($validated['is_primary'] ?? false));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Venue assigned.')]);

        return back();
    }

    public function destroy(string $event, string $venue, ConsoleScope $scope, ActionDispatcher $dispatcher): RedirectResponse
    {
        [$eventModel, $venueModel] = $this->resolvePair($event, $venue, $scope, $dispatcher);

        $dispatcher->dispatch(UnassignVenue::class, $eventModel, $venueModel);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Venue removed.')]);

        return back();
    }

    /**
     * @return array{0: Event, 1: Venue}
     */
    private function resolvePair(string $event, string $venue, ConsoleScope $scope, ActionDispatcher $dispatcher): array
    {
        $eventModel = $dispatcher->query(EventsAdminQuery::class, $scope->brandIds())->whereKey($event)->firstOrFail();
        $venueModel = $dispatcher->query(VenuesAdminQuery::class, $scope->brandIds())->whereKey($venue)->firstOrFail();

        return [$eventModel, $venueModel];
    }
}
