<?php

declare(strict_types=1);

namespace Konventix\Platform\Audience;

/**
 * One module's answer to "which ticket of this person counts for this
 * event?" (D-PLT-23, ADR-0085). Admission is the only contributor: it
 * answers from `admissions` with the rule D-CMP-40 settles. Tagged with
 * {@see TicketHolding::TAG} in the contributing module's provider; Platform
 * imports none of them (ADR-0004).
 *
 * Implementations run on any host and from listeners — escape `BrandScope`
 * and filter on the ids they are given (`.ai/rules/app-modules-src.md`).
 * Stateless, and deterministic: the same rows give the same answer.
 */
interface TicketHoldingContributor
{
    /**
     * The admission (ULID) that makes this person a ticket holder for the
     * event, or null when they hold none.
     */
    public function admissionIdFor(string $userId, string $eventId): ?string;
}
