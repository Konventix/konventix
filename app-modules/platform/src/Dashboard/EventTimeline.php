<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Carbon\CarbonImmutable;

/**
 * "Which event is next, which came before it, which ended in this period?"
 * — the console dashboard's event questions (ADR-0015 step 2 R10).
 * Registration and Admission know events only through their own summary
 * tables, which hold no lifecycle state and no predecessor, and may not
 * import Event (ADR-0004); Event owns both. Platform binds `NoEventTimeline`,
 * which knows no events; Event rebinds this contract to its reader over the
 * `events` table — the `BrandTimezones` pattern. Every time is an instant.
 */
interface EventTimeline
{
    /** The brand's running event (earliest end first), else its published event with the earliest end that has not ended. */
    public function next(string $brandId, CarbonImmutable $now): ?TimelineEvent;

    /** The event's predecessor (`predecessor_event_id`), else the brand's latest non-draft, non-cancelled event that started before it. */
    public function previous(string $brandId, string $eventId): ?TimelineEvent;

    /** @return list<TimelineEvent> the brand's non-cancelled events whose end lies in [$from, $to), by end */
    public function endedBetween(string $brandId, CarbonImmutable $from, CarbonImmutable $to): array;
}
