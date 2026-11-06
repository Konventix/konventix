<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Konventix\Commerce\Actions\CancelUncollectedOnSiteOrders;
use Konventix\Commerce\Data\EventRevenueStatsData;
use Konventix\Commerce\Orders\EventCommerceStats;
use Konventix\Commerce\Queries\EventCreditNotesQuery;
use Konventix\Commerce\Queries\EventOrdersQuery;
use Konventix\Commerce\Queries\OrderPaymentsQuery;
use Konventix\Commerce\Queries\PickupOrdersQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the money numbers of one event (#92), consumed by the
 * `commerce/EventRevenueCard` component Commerce registers in Event's
 * `event.admin.dashboard` slot (ADR-0004: the card fetches its own data).
 *
 * Read through `EventOrdersQuery` / `EventCreditNotesQuery` (`ViewOrders`,
 * ADR-0015), inside the console's brands, so an event of another brand reads
 * as no orders. The figures are `Orders\EventCommerceStats`' (#744), shared with
 * the token API; this adds only the console's own button flags.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CommerceStatsController
{
    public function __invoke(string $event, ActionDispatcher $dispatcher, ConsoleScope $scope, EventCommerceStats $stats): JsonResponse
    {
        $brandIds = $scope->brandIds();

        $figures = $stats->forEvent(
            $dispatcher->query(EventOrdersQuery::class, $brandIds, $event),
            $dispatcher->query(EventOrdersQuery::class, $brandIds, $event, true),
            $dispatcher->query(EventCreditNotesQuery::class, $brandIds, $event),
            $dispatcher->query(OrderPaymentsQuery::class, $brandIds),
        );
        $canHandOver = $dispatcher->canQuery(PickupOrdersQuery::class);

        return response()->json(EventRevenueStatsData::ofStats(
            $figures,
            // The cash desk's own capability, `BookPayment` (ADR-0018).
            canBook: $dispatcher->can(CancelUncollectedOnSiteOrders::class, $event, $brandIds),
            // The pickup point's console (F5d, D-COM-31): offered to whoever may hand
            // goods over, and only once the event has a paid pickup order to hand over.
            canHandOver: $canHandOver,
            pickupOrders: $canHandOver ? $dispatcher->query(PickupOrdersQuery::class, $brandIds, $event)->count() : 0,
        ));
    }
}
