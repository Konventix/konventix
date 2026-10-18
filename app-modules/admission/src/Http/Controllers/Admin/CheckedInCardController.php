<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Konventix\Admission\Data\CheckedInCardData;
use Konventix\Admission\Data\CheckedInEventData;
use Konventix\Admission\Queries\EventAdmissionStatsQuery;
use Konventix\Admission\Stats\EventAdmissionStats;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * The "Heute eingecheckt" dashboard card's figures (#515, step-2 addendum
 * §4): per selected brand whose next event (Event answers, `EventTimeline`)
 * is running, the event desk's two figures — guests checked in on the
 * current event day against guest tickets. Live; never cached.
 *
 * `EventAdmissionStatsQuery` is dispatched once up front as the capability
 * gate, so a person without `admission.view-admissions` gets 403 and the
 * denial is logged whether or not any brand has a next event; the per-event
 * read dispatches it again for running events only. Every
 * dependency is method-injected (Octane).
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class CheckedInCardController
{
    public function __invoke(
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        EventTimeline $timeline,
        EventAdmissionStats $stats,
        ConsoleScope $scope,
    ): JsonResponse {
        $now = CarbonImmutable::now();
        $names = $scope->brandNames();
        $events = [];

        // Pure capability gate: runs the dispatcher's check and denial log before any brand is looked at,
        // so the answer for a reader without view-admissions never depends on whether an event is next.
        $dispatcher->query(EventAdmissionStatsQuery::class, '');

        foreach ($selection->brandIds() as $brandId) {
            $event = $timeline->next($brandId, $now);

            if ($event === null) {
                continue;
            }

            if (! $event->running) {
                continue;
            }

            $admissions = $dispatcher->query(EventAdmissionStatsQuery::class, $event->id)->forBrand($brandId);

            $guests = $stats->guestCheckIns(clone $admissions, $brandId, LatestAcceptedCheckIn::dayFor($brandId, $event->id, $now));

            $events[] = new CheckedInEventData(
                brandId: $brandId,
                brandName: $names[$brandId] ?? $brandId,
                eventId: $event->id,
                eventName: $event->name,
                checkedIn: $guests->checkedIn,
                guestTickets: $guests->issuedGuests,
            );
        }

        return response()->json(new CheckedInCardData($events));
    }
}
