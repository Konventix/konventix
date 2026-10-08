<?php

declare(strict_types=1);

namespace Konventix\Platform\Audience;

/**
 * One module's answer to "does this person belong to this event?"
 * (D-AUD-01). Registration answers for confirmed registrations, Admission
 * for held tickets, Staffing for accepted shifts. Tagged with
 * {@see EventAudience::TAG} in the contributing module's provider; Platform
 * imports none of them (ADR-0004).
 *
 * Implementations run on any host — escape `BrandScope` and filter on the
 * ids they are given (`.ai/rules/app-modules-src.md`). Stateless.
 */
interface EventAudienceContributor
{
    public function includes(string $userId, string $eventId): bool;

    /**
     * The brand's events this person belongs to, for list filtering.
     *
     * @return list<string>
     */
    public function eventIdsFor(string $userId, string $brandId): array;

    /**
     * Everyone who belongs to this event by this module's rule — for issuing
     * to an event's audience (coupons spec §9, R7). Unordered, may repeat.
     *
     * @return list<string>
     */
    public function userIdsFor(string $eventId): array;
}
