<?php

declare(strict_types=1);

namespace Konventix\Agenda\Events;

/**
 * **Projection-only backfill** (competition board design §8.2), emitted by
 * `agenda:announce-items` once per item of every brand and state. Not a
 * lifecycle event: only a read model may listen, and a replay changes
 * nothing once every row is projected. `published` false tells a consumer to
 * forget whatever it holds for the item. Instants are ISO 8601.
 */
final readonly class AgendaItemAnnounced
{
    public function __construct(
        public string $agendaItemId,
        public string $eventId,
        public string $brandId,
        public string $title,
        public ?string $startsAt,
        public ?string $endsAt,
        public ?string $competitionPause,
        public ?float $competitionPauseFactor,
        public bool $published,
    ) {}
}
