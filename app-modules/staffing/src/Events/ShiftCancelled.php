<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A shift was cancelled. Its live assignments were released first, each with
 * its own `AssignmentReleased` (reason `shift_cancelled`).
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class ShiftCancelled
{
    public function __construct(
        public string $shiftId,
        public string $teamId,
        public string $eventId,
        public string $brandId,
        public string $cancelledAt,
    ) {}
}
