<?php

declare(strict_types=1);

namespace Konventix\Event\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Konventix\Event\Data\NextEventCardData;
use Konventix\Event\Data\NextEventData;
use Konventix\Event\Queries\EventsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Brands\BrandTimezones;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The "Nächstes Event" dashboard card's figures (#525, addendum §4): per
 * selected brand its next event — the running one, else the published one
 * ending soonest (`EventTimeline`) — with name, start and end in the brand's
 * zone, and either "running" or the days to the start. Read live; the
 * next-event zone is never cached.
 *
 * `EventsAdminQuery` is dispatched before anything is read, so a person
 * without `event.view-events` gets 403 and the denial is logged even when no
 * brand has an upcoming event. Every dependency is method-injected: the
 * selection, the scope and the timeline are request-bound or swapped in
 * tests, and a controller instance outlives the request under Octane.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class NextEventCardController
{
    public function __invoke(
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        EventTimeline $timeline,
        BrandTimezones $zones,
        ConsoleScope $scope,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        // Pure capability gate: the builder is never run.
        $dispatcher->query(EventsAdminQuery::class, $brandIds);
        $names = $scope->brandNames();
        $now = CarbonImmutable::now();
        $events = [];

        foreach ($brandIds as $brandId) {
            $event = $timeline->next($brandId, $now);

            if ($event === null) {
                continue;
            }

            $events[] = NextEventData::of($event, $names[$brandId] ?? $brandId, $zones->for($brandId), $now);
        }

        return response()->json(new NextEventCardData($events));
    }
}
