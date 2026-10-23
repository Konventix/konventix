<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The typed payload for `resources.row-seat-reminder` (#614, D-RES-13): the
 * reminder seven days and one day before the event, to a holder of a row
 * ticket who has not picked a seat in the row and to the buyer while tickets
 * have no holder. One mail for somebody who is both, hence both counts:
 * `seatsToPick` — their own tickets without a seat (0 for a buyer who only
 * hands out), `notHandedOut` — the registration's tickets without a holder
 * (0 for a holder who is not the buyer).
 *
 * `pickUrl` opens the per-ticket picker of the holder's first ticket without a
 * seat, `ticketsUrl` the buyer's registration page, where tickets are handed
 * on; each is null when it has nothing to say or the brand has no host to
 * link into. `groupName` is the clan or team name on the row, when the buyer
 * set one. `eventStartsAt` is the start on the event's own clock, the zone
 * named. The text is the same at both stages: it names the date, not "in a
 * week".
 */
#[TypeScript]
final class RowSeatReminderMailData extends Data
{
    public function __construct(
        public readonly ?string $recipientName,
        public readonly string $eventName,
        public readonly string $eventStartsAt,
        public readonly string $rowLabel,
        public readonly ?string $groupName,
        public readonly int $seatsToPick,
        public readonly int $notHandedOut,
        public readonly ?string $pickUrl,
        public readonly ?string $ticketsUrl,
    ) {}
}
