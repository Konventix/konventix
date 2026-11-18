<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A crew member no longer has a seat at the event (#803): the lead took it
 * back, or the person left the crew. Registration cancels the system-managed
 * registration, which releases the place.
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class CrewSeatRevoked
{
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $userId,
    ) {}
}
