<?php

declare(strict_types=1);

namespace Konventix\Platform\Dashboard;

use Carbon\CarbonImmutable;

/**
 * The default answer: no event is known. A build without the Event module
 * shows the dashboard's empty states instead of failing; Event rebinds the
 * contract to its own reader.
 */
final class NoEventTimeline implements EventTimeline
{
    public function next(string $brandId, CarbonImmutable $now): ?TimelineEvent
    {
        return null;
    }

    public function previous(string $brandId, string $eventId): ?TimelineEvent
    {
        return null;
    }

    /** @return list<TimelineEvent> */
    public function endedBetween(string $brandId, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [];
    }
}
