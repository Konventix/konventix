<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

/**
 * Who holds a ticket for an event, for an announcement whose notification
 * is meant for that event's admitted participants (#102).
 *
 * Consumer-owned — the `BrandAudience` shape: Messaging declares what it
 * needs and Admission binds the answer, so Messaging never reads
 * `admissions` itself (ADR-0004). The answer is every account that holds an
 * assigned admission (`holder_user_id`) for the event on that brand, each
 * once — not a check-in state. Account state and membership are not this
 * answer's concern: Messaging narrows the ids through
 * `BrandAudience::activeMembersAmong()`, because Identity owns what
 * "active" and "member" mean.
 *
 * Implementations hold no scoped state: a queued listener constructor-injects
 * this, and the dispatcher builds listeners once per worker
 * (`.ai/rules/listeners.md`).
 */
interface AdmittedAudience
{
    /**
     * @return iterable<string> user ids, each once
     */
    public function admittedIdsOf(string $brandId, string $eventId): iterable;
}
