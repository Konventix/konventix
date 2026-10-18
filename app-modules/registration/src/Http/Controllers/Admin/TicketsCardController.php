<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Registration\Data\TicketsCardData;
use Konventix\Registration\Data\TicketsEventData;
use Konventix\Registration\Queries\TicketAvailabilityQuery;
use Konventix\Registration\Stats\EventRegistrationStats;

/**
 * The "Tickets der nächsten Veranstaltung" dashboard card's figures (#514,
 * step-2 addendum §4): per selected brand its next event (Event answers,
 * `EventTimeline`) and that event's ticket types, sold against capacity,
 * read live — the next-event zone is never cached.
 *
 * The Query is dispatched before anything is read, so a person without
 * `registration.view-registrations` gets 403 and the denial is logged.
 * Every dependency is method-injected: the selection, the scope and the
 * timeline are request-bound or swapped in tests, and a controller instance
 * outlives the request under Octane.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class TicketsCardController
{
    public function __invoke(
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        EventTimeline $timeline,
        EventRegistrationStats $stats,
        ConsoleScope $scope,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        $registrations = $dispatcher->query(TicketAvailabilityQuery::class, $brandIds);
        $names = $scope->brandNames();
        $now = CarbonImmutable::now();
        $events = [];

        foreach ($brandIds as $brandId) {
            $event = $timeline->next($brandId, $now);

            if ($event === null) {
                continue;
            }

            $ofEvent = (clone $registrations)->forBrand($brandId)->where('event_id', $event->id);
            $events[] = TicketsEventData::of($event, $names[$brandId] ?? $brandId, $stats->ticketTypes($ofEvent, $event->id));
        }

        return response()->json(new TicketsCardData($events));
    }
}
