<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A crew member was given a seat in a seating category of the event (#803),
 * or the category they sit in changed. Registration listens and keeps a free,
 * system-managed registration that carries the seating grant; Staffing knows
 * nothing of registrations (ADR-0004, ADR-0005: the seat is a Registration
 * entitlement, the crew ticket stays an Admission).
 *
 * Sent after commit. It says what happened, not what is true: the listener
 * reads the event and creates nothing twice, and a later `CrewSeatRevoked`
 * wins whatever order they arrive in. `resourceTypeName` travels with it so
 * Registration names its type without reading Resources.
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class CrewSeatGranted
{
    public function __construct(
        public string $brandId,
        public string $eventId,
        public string $userId,
        public string $resourceTypeId,
        public string $resourceTypeName,
    ) {}
}
