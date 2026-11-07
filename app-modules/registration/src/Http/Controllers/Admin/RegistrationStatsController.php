<?php

declare(strict_types=1);

namespace Konventix\Registration\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Registration\Data\RegistrationEventStatsData;
use Konventix\Registration\Queries\EventRegistrationStatsQuery;
use Konventix\Registration\Stats\EventRegistrationStats;

/**
 * Operator console: per-event registration numbers (ADR-0029), consumed by
 * the `registration/EventStatsCard` component the Event admin dashboard
 * renders through its `event.admin.dashboard` UI slot. Event never queries
 * this module's models directly — it only knows the slot's component name
 * and the event ULID; this endpoint is how the card gets its own data.
 *
 * ADR-0015 (addendum §2.3): the event's registrations come through
 * `EventRegistrationStatsQuery` (`view-registrations`, narrowed to the
 * console scope), the figures from `Stats\EventRegistrationStats`, which the
 * console dashboard's tickets card shares. An unknown event, or one outside
 * the console scope, answers 200 with empty figures, as it always did.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class RegistrationStatsController
{
    public function __invoke(string $event, ActionDispatcher $dispatcher, EventRegistrationStats $stats): JsonResponse
    {
        return response()->json(RegistrationEventStatsData::fromStats($stats->forEvent($dispatcher->query(EventRegistrationStatsQuery::class, $event), $event)));
    }
}
