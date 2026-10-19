<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Dashboard\DashboardSelection;
use Konventix\Platform\Dashboard\EventTimeline;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Resources\Data\SeatsCardData;
use Konventix\Resources\Data\SeatsEventData;
use Konventix\Resources\Enums\BookingState;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Queries\UnplacedClaimsQuery;

/**
 * The "Plätze der nächsten Veranstaltung" dashboard card's figures (#524,
 * addendum §4): per selected brand its next event (Event answers,
 * `EventTimeline`) and the places of that event's published plans, read live
 * — the next-event zone is never cached. A brand whose next event has no
 * published plan has no row.
 *
 * The Query is dispatched before anything is read, so a person without
 * `resources.view-resources` gets 403 and the denial is logged even when no
 * brand has a next event. Every dependency is method-injected: the selection,
 * the scope and the timeline are request-bound or swapped in tests, and a
 * controller instance outlives the request under Octane.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class SeatsCardController
{
    public function __invoke(
        ActionDispatcher $dispatcher,
        DashboardSelection $selection,
        EventTimeline $timeline,
        ConsoleScope $scope,
    ): JsonResponse {
        $brandIds = $selection->brandIds();
        // Pure capability gate: the builder is never run.
        $dispatcher->query(EventPlanSeatsQuery::class, $brandIds, '');
        $names = $scope->brandNames();
        $now = CarbonImmutable::now();
        $events = [];

        foreach ($brandIds as $brandId) {
            $event = $timeline->next($brandId, $now);

            if ($event === null) {
                continue;
            }

            $plans = $dispatcher->query(EventPlanSeatsQuery::class, [$brandId], $event->id)->toBase()->get();

            if ($plans->isEmpty()) {
                continue;
            }

            $events[] = SeatsEventData::of(
                $event,
                $names[$brandId] ?? $brandId,
                $plans,
                $this->unplacedSeats($dispatcher, $brandId, $event->id),
            );
        }

        return response()->json(new SeatsCardData($events));
    }

    /**
     * The seats of the event's open claims (`UnplacedClaimsQuery`: unplaced,
     * or placed with fewer occupying bookings than seats) that hold no
     * held or confirmed booking yet — so a seat held in a half-placed group
     * is counted once, as held, and never again as unplaced.
     */
    private function unplacedSeats(ActionDispatcher $dispatcher, string $brandId, string $eventId): int
    {
        $occupying = BookingState::occupyingValues();
        $marks = implode(',', array_fill(0, count($occupying), '?'));

        $row = $dispatcher->query(UnplacedClaimsQuery::class, [$brandId], $eventId)
            ->reorder()
            ->toBase()
            ->selectRaw(
                "coalesce(sum(greatest(resource_claims.quantity - (select count(*) from resource_bookings b where b.claim_id = resource_claims.id and b.state in ({$marks})), 0)), 0) as seats",
                $occupying,
            )
            ->first();

        return (int) ($row->seats ?? 0);
    }
}
