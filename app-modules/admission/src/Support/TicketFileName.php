<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Models\EventSummary;

/**
 * The download name of a ticket file (design §4.1, §7): `<prefix>-<event
 * slug>.pdf`, the event's ULID when its summary has not arrived yet. Read
 * from this module's own event summary, for a file the controller already
 * authorized through its Query.
 */
final class TicketFileName
{
    public function for(string $prefix, string $eventId): string
    {
        $slug = EventSummary::query()->where('event_id', $eventId)->value('slug') ?? $eventId;

        return sprintf('%s-%s.pdf', $prefix, (string) $slug);
    }
}
