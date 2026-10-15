<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Resources\Queries\EventPlanSeatsQuery;
use Konventix\Resources\Queries\UnplacedClaimsQuery;

/**
 * Operator console: the seat figures of one event's published plans (#92),
 * consumed by the `resources/EventSeatsCard` component Resources registers in
 * Event's `event.admin.dashboard` slot (ADR-0004: the card fetches its own
 * data). Read through `EventPlanSeatsQuery` (`ViewResources`, ADR-0015) inside
 * the console's brands: an event of another brand reads as no plans, and an
 * account without the capability is refused (403), which hides the card.
 *
 * `plans` is empty when the event has no published plan, and the card then
 * renders nothing.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class PlanStatsController
{
    public function __invoke(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope): JsonResponse
    {
        $plans = $dispatcher->query(EventPlanSeatsQuery::class, $scope->brandIds(), $event)
            ->toBase()
            ->get()
            ->map(function (object $row): array {
                $places = (int) $row->places;
                $blocked = (int) $row->blocked;
                $booked = (int) $row->booked;
                $held = (int) $row->held;

                return [
                    'id' => (string) $row->plan_id,
                    'name' => (string) $row->name,
                    'floorLabel' => $row->floor_label === null ? null : (string) $row->floor_label,
                    'places' => $places,
                    'booked' => $booked,
                    'held' => $held,
                    'blocked' => $blocked,
                    'free' => $places - $blocked - $booked - $held,
                ];
            })
            ->values();

        return response()->json([
            'plans' => $plans,
            'unplaced' => $dispatcher->query(UnplacedClaimsQuery::class, $scope->brandIds(), $event)->count(),
            'total' => [
                'places' => $plans->sum('places'),
                'booked' => $plans->sum('booked'),
                'held' => $plans->sum('held'),
                'blocked' => $plans->sum('blocked'),
                'free' => $plans->sum('free'),
            ],
        ]);
    }
}
