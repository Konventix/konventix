<?php

declare(strict_types=1);

namespace Konventix\Platform\Audience;

/**
 * "Was this person checked in at this event?" (coupons spec §5, D-CPN-06)
 * — a permanent fact, unlike `EventAudience`'s "belongs to it now". Asked
 * by Commerce for a coupon's `event_attended` rule; answered by Admission
 * from its check-in records. Platform imports neither (ADR-0004).
 *
 * No default binding: a caller checks `app()->bound(EventAttendance::class)`
 * and reads an unbound contract as false — fail closed, as D-AUD-01.
 * Implementations run on any host: escape the brand scope and filter on the
 * ids they are given (`.ai/rules/app-modules-src.md`).
 */
interface EventAttendance
{
    public function attended(string $userId, string $eventId): bool;
}
