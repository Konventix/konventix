<?php

declare(strict_types=1);

namespace Konventix\Content\Actions\Concerns;

use Illuminate\Validation\ValidationException;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Enums\ContentType;

/**
 * `registered` and `admitted` name people relative to the entry's event
 * (#25, #102), and no brand-level "current event" exists to stand in for a
 * missing one. So an announcement that picks either without an event is an
 * editor mistake, answered as a field error on save rather than a wave that
 * quietly reaches everyone. The wave's own fallback to all members stays as a
 * defensive net for rows that predate this check.
 *
 * Other types are not checked: they store `members` whatever was sent.
 */
trait GuardsNotificationAudience
{
    private function guardNotificationAudience(ContentEntryData $data): void
    {
        if ($data->type !== ContentType::Announcement
            || ! $data->notificationAudience->needsEvent()
            || $data->eventId !== null) {
            return;
        }

        throw ValidationException::withMessages([
            'notificationAudience' => __('An event-bound audience needs an event on the announcement.'),
        ]);
    }
}
