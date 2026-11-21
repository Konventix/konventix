<?php

declare(strict_types=1);

namespace Konventix\Event\Events;

/**
 * The event's switch for names on its public seat plan changed (ADR-0089
 * §2): `true` when the organizer lets a person who opted in be named by
 * their handle on the plan.
 *
 * The shape of `EventAttendeeListPolicyChanged`, for the same reason:
 * Resources draws the plan and may not read Event's models (ADR-0004), so
 * this contract event is the only way it learns the switch. The payload
 * carries the complete current value, so consumers replace rather than patch
 * and a replay converges. Also emitted at creation, not only on change.
 */
final readonly class EventSeatNamesPolicyChanged
{
    public function __construct(
        public string $eventId,
        public string $brandId,
        public bool $seatNamesPublic,
        /**
         * #817 (ADR-0089, amendment #817): `true` when a signed-in attendee of the event
         * sees the handle on every occupied place, whatever the occupant chose
         * for the public plan. Defaults to off for a payload from before it.
         */
        public bool $seatNamesAttendees = false,
    ) {}
}
