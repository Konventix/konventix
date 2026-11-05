<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A person joined the crew of an event (#661, D-CRW-02): a lead added them to
 * the crew list, or an active shift assignment made them crew.
 *
 * **This is the event Admission listens to.** Staffing decides who is crew and
 * says so; Admission issues the one crew ticket of the person and event and
 * reads nothing of Staffing (ADR-0004). It replaces `AssignmentAccepted` as
 * that contract. Sent after commit, once per person and event; a person who
 * is crew already, by hand or by shift, does not send it again.
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class CrewMemberAdded
{
    public function __construct(
        public string $crewMemberId,
        public string $eventId,
        public string $brandId,
        public string $userId,
        public string $addedAt,
    ) {}
}
