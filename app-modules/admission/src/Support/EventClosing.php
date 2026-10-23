<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Exceptions\EventClosedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventSummary;

/**
 * Reading whether the event of a ticket is over (D-ADM-10, ADR-0092): the
 * guard every self-service holder change runs beside
 * `AdmissionLocks::refuseHolderChange()`, and the flag the ticket manager and
 * the claim landing page read.
 *
 * "Over" is the lifecycle, not the clock and not the import marker:
 * `EventSummary::$closed_at` is stamped by `ProjectEventSummary` when Admission
 * hears `EventConcluded`, `EventArchived` or `EventCancelled`, and nothing
 * else sets it. A past event that is still `published` stays open until the
 * organiser concludes it; an imported event arrives concluded and is locked at
 * once. An event without a summary row is open — fail open on purpose, because
 * the refusal is a convenience for organisers and the row exists for every
 * event that was created or announced since the projection.
 *
 * Only **self-service** is refused: the buyer and the claimant. An organiser
 * at the desk (`ACTOR_OPERATOR`) and the system correct what they must, so
 * callers pass `refuseSelfService()` only on the buyer's and claimant's paths.
 * Like the ticket-lock guard it belongs **inside** the caller's transaction,
 * after the admission row is locked `FOR UPDATE`, and it escapes `BrandScope`
 * and names the admission's own brand (`.ai/rules/app-modules-src.md`).
 */
final class EventClosing
{
    /**
     * Whether the event is over, by the admission's own brand and event.
     */
    public static function isClosed(string $brandId, string $eventId): bool
    {
        return EventSummary::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereNotNull('closed_at')
            ->exists();
    }

    /**
     * Throws when the admission's event is over.
     *
     * @throws EventClosedException
     */
    public static function refuseSelfService(Admission $admission): void
    {
        if (self::isClosed($admission->brand_id, $admission->event_id)) {
            throw EventClosedException::selfService();
        }
    }
}
