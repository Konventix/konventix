<?php

declare(strict_types=1);

namespace Konventix\Platform\Audience;

/**
 * "Is this person on the event's crew right now?" as one Platform contract
 * (#661, D-CRW-02), answered by Staffing from its crew list.
 *
 * Admission asks it before it acts on `CrewMemberAdded` or
 * `CrewMemberRemoved`. Both are handled after the commit that caused them, so
 * two commits in quick succession can reach Admission in the opposite order;
 * the event says what happened, this says what is true, and the ticket follows
 * what is true (ADR-0004 keeps Admission out of Staffing's tables, hence a
 * contract and not a query).
 *
 * Not memoised: a listener asks again after a later change and must see it.
 */
interface CrewRoster
{
    public function isCrew(string $brandId, string $eventId, string $userId): bool;
}
