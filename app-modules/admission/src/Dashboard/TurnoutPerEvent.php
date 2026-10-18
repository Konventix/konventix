<?php

declare(strict_types=1);

namespace Konventix\Admission\Dashboard;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Stats\EventAdmissionStats;
use Konventix\Platform\Dashboard\DashboardPeriod;
use Konventix\Platform\Dashboard\EventTimeline;

/**
 * One brand's turnout per ended event (#515, step-2 addendum §4): the events
 * Event says ended in the period (`EventTimeline::endedBetween()`, R10 —
 * cancelled ones are not among them), and per event the guests with any
 * standing `in` check-in against the guest tickets, both as
 * `EventAdmissionStats` reads them for the event desk (a guest in on two
 * days counts once; crew and revoked tickets are not guests' tickets). An
 * event without a single guest ticket is left out. Per-event reads use the
 * `admissions.event_id` and `check_ins (admission_id, result)` indexes.
 *
 * An event still running (ending after now) is not ended: the upper bound is
 * `min(period end, now)`.
 *
 * Answers plain arrays (DashboardCache). Resolved per request by the
 * controller's method injection, never bound as a singleton.
 */
final readonly class TurnoutPerEvent
{
    public function __construct(
        private EventTimeline $timeline,
        private EventAdmissionStats $stats,
    ) {}

    /**
     * @param  Builder<Admission>  $admissions  TurnoutQuery's builder, already authorised
     * @return list<array{eventId: string, eventName: string, endsAt: string, checkedIn: int, guestTickets: int}>
     */
    public function forBrand(Builder $admissions, string $brandId, DashboardPeriod $period): array
    {
        $rows = [];

        foreach ($this->timeline->endedBetween($brandId, $period->start, $period->end->min(CarbonImmutable::now())) as $event) {
            $ofEvent = (clone $admissions)->forBrand($brandId)->where('event_id', $event->id);
            $guests = $this->stats->guestCheckIns(clone $ofEvent, $brandId, null);

            if ($guests->issuedGuests === 0) {
                continue;
            }

            $rows[] = [
                'eventId' => $event->id,
                'eventName' => $event->name,
                'endsAt' => $event->endsAt->utc()->toIso8601String(),
                'checkedIn' => $guests->checkedIn,
                'guestTickets' => $guests->issuedGuests,
            ];
        }

        return $rows;
    }
}
