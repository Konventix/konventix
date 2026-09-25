<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

/**
 * Who is registered for an event, for an announcement whose notification
 * is meant for that event's registrants (#102).
 *
 * Consumer-owned — the `BrandAudience` shape: Messaging declares what it
 * needs and Registration binds the answer, so Messaging never reads
 * `registrations` itself (ADR-0004). The answer is every account holding a
 * **confirmed** registration for the event on that brand, each once.
 * Account state and membership are not this answer's concern: Messaging
 * narrows the ids through `BrandAudience::activeMembersAmong()`, because
 * Identity owns what "active" and "member" mean.
 *
 * Implementations hold no scoped state: a queued listener constructor-injects
 * this, and the dispatcher builds listeners once per worker
 * (`.ai/rules/listeners.md`).
 */
interface RegisteredAudience
{
    /**
     * @return iterable<string> user ids, each once
     */
    public function registeredIdsOf(string $brandId, string $eventId): iterable;
}
