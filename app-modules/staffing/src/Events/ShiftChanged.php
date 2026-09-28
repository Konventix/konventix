<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A published shift moved in time or to another team — the change the people
 * on it need to hear about. Title and role edits do not emit it.
 *
 * `startsAt`/`endsAt` are the new window as ISO-8601 instants. Payload is
 * scalars/ULIDs only (ADR-0004).
 */
final readonly class ShiftChanged
{
    public function __construct(
        public string $shiftId,
        public string $teamId,
        public string $eventId,
        public string $brandId,
        public string $startsAt,
        public string $endsAt,
        public string $changedAt,
    ) {}
}
