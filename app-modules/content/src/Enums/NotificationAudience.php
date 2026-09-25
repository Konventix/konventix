<?php

declare(strict_types=1);

namespace Konventix\Content\Enums;

/**
 * Whom an announcement's *notification* is addressed to (#25, #102).
 *
 * Separate from `Audience`, which says who may *read* the page — D-CNT-07
 * keeps that two-valued, and this never gates reading. Like `Urgency`
 * (D-CNT-08) it is an intent: Content names the set, Messaging resolves it
 * through the owning modules' contracts, so Content stays uncoupled from
 * Registration and Admission state.
 *
 * `registered` and `admitted` refer to the entry's `event_id`; an
 * announcement without an event cannot choose them (`CreateEntry`,
 * `UpdateEntry`).
 */
enum NotificationAudience: string
{
    case Members = 'members';
    case Registered = 'registered';
    case Admitted = 'admitted';

    /**
     * Whether the set is relative to the entry's event.
     */
    public function needsEvent(): bool
    {
        return $this !== self::Members;
    }
}
