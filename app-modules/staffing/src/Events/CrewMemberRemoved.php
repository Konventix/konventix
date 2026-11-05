<?php

declare(strict_types=1);

namespace Konventix\Staffing\Events;

/**
 * A person is no longer crew of an event (#661, D-CRW-02): a lead removed
 * them, or their last active shift assignment ended and nobody had added them
 * by hand. Admission revokes their crew ticket, also after a check-in (the
 * rule of #130): whoever is not crew keeps no door access.
 *
 * `crewMemberId` is null when no list row was left to name: a person who
 * became crew through a shift before the list existed. Admission revokes by
 * person and event, so the answer is the same.
 *
 * Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class CrewMemberRemoved
{
    public function __construct(
        public ?string $crewMemberId,
        public string $eventId,
        public string $brandId,
        public string $userId,
        public string $removedAt,
    ) {}
}
