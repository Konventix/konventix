<?php

declare(strict_types=1);

namespace Konventix\Messaging\Contracts;

/**
 * Who belongs to a brand, for a fan-out that must stay inside it (#354).
 *
 * Consumer-owned — the `SubjectResolver` shape: Messaging declares what it
 * needs and Identity binds the answer, so Messaging never reads
 * `brand_memberships` or `users` itself (ADR-0004). The answer is every
 * active account with a membership of the brand, each once. Placeholder
 * accounts (`…@pending.invalid`) are included on purpose: Messaging refuses
 * their mail channel with its own predicate and still reaches them in-app,
 * which is how a Steam-only account learns anything at all.
 *
 * Implementations hold no scoped state: a queued listener constructor-injects
 * this, and the dispatcher builds listeners once per worker
 * (`.ai/rules/listeners.md`).
 */
interface BrandAudience
{
    /**
     * @return iterable<string> user ids, each once
     */
    public function memberIdsOf(string $brandId): iterable;

    /**
     * The narrowing an event-based audience goes through (#102): Registration
     * and Admission answer who is registered or holds a ticket, but only
     * Identity knows whether that account is active and a member of the
     * brand. Callers pass at most one chunk (500 ids).
     *
     * @param  list<string>  $userIds
     * @return list<string> the subset that are active members of the brand, sorted, each once
     */
    public function activeMembersAmong(string $brandId, array $userIds): array;
}
