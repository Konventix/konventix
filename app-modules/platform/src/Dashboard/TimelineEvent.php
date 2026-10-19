<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Carbon\CarbonImmutable;

/**
 * One event as the dashboard's timeline answers it (ADR-0015 step 2 R10):
 * ids and a name, and the start and end as real instants in UTC — the
 * owner has already converted its wall clock (ADR-0027). `running` is the
 * lifecycle state `running`, set by the organiser, not a clock comparison.
 */
final readonly class TimelineEvent
{
    public function __construct(
        public string $id,
        public string $brandId,
        public string $name,
        public CarbonImmutable $startsAt,
        public CarbonImmutable $endsAt,
        public bool $running,
    ) {}

    /**
     * Calendar days from the local day of `$now` to the local day of the
     * start, in `$timezone`, counted on the calendar (a daylight-saving day
     * has 23 or 25 hours), and never below 0: the start day answers 0, and so
     * does an event that has already started.
     */
    public function daysToStart(CarbonImmutable $now, string $timezone): int
    {
        $today = CarbonImmutable::parse($now->setTimezone($timezone)->toDateString(), 'UTC');
        $startDay = CarbonImmutable::parse($this->startsAt->setTimezone($timezone)->toDateString(), 'UTC');

        return max(0, (int) round($today->diffInDays($startDay, false)));
    }
}
