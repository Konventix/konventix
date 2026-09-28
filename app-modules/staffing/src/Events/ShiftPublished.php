<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A draft shift became visible to volunteers. Emitted once per shift.
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class ShiftPublished
{
    public function __construct(
        public string $shiftId,
        public string $teamId,
        public string $eventId,
        public string $brandId,
        public string $publishedAt,
    ) {}
}
