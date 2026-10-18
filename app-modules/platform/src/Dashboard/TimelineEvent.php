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
}
