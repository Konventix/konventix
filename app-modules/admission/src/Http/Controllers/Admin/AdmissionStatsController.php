<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Konventix\Admission\Http\Controllers\Admin\Concerns\ResolvesConsoleRows;
use Konventix\Admission\Queries\AdmissionStatsEventQuery;
use Konventix\Admission\Queries\EventAdmissionStatsQuery;
use Konventix\Admission\Stats\EventAdmissionStats;
use Konventix\Admission\Support\LatestAcceptedCheckIn;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: per-event admission numbers (ADR-0029), consumed by the
 * `admission/EventStatsCard` component the Event admin dashboard renders
 * through its `event.admin.dashboard` UI slot. Event never queries this
 * module's models — it only knows the slot's component name and the event
 * ULID; this endpoint is how the card gets its own data.
 *
 * The event is read through `AdmissionStatsEventQuery` (403 without
 * `view-admissions`, then 404 for an event outside the console scope or one
 * this module has no summary of, #329 final review I2), the admissions
 * through `EventAdmissionStatsQuery`, and the figures are
 * `Stats\EventAdmissionStats`' — the same the console dashboard's
 * checked-in card shows. Checked in counts the door's day that covers now.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class AdmissionStatsController
{
    use ResolvesConsoleRows;

    public function __invoke(string $event, ActionDispatcher $dispatcher, EventAdmissionStats $stats): JsonResponse
    {
        $summary = $this->resolveEvent($dispatcher, AdmissionStatsEventQuery::class, $event);
        $admissions = $dispatcher->query(EventAdmissionStatsQuery::class, $summary->event_id);

        $guests = $stats->guestCheckIns(
            $admissions,
            $summary->brand_id,
            LatestAcceptedCheckIn::dayFor($summary->brand_id, $summary->event_id, now()),
        );

        return response()->json([
            'counts' => $stats->stateCounts($admissions),
            'total' => (clone $admissions)->count(),
            'checkedIn' => $guests->checkedIn,
            'issuedGuests' => $guests->issuedGuests,
        ]);
    }
}
