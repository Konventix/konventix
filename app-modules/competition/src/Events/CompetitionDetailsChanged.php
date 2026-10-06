<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * An announced competition's name, slug or event changed (#332). Emitted
 * after commit by the console's update path for a non-draft competition, once
 * per save; never for a draft (nothing outside this module has heard of it),
 * an unchanged save, or a start move, which stays `CompetitionRescheduled`.
 *
 * The payload is the whole truth about the block's identity, so a consumer
 * can upsert without keeping a copy. `previousEventId` is set only when the
 * event changed (possible only before the first entrant): Agenda moves the
 * block and drops the organizer's selection in the old programme. `startsAt`
 * rides along for context; it is not this event's to change.
 *
 * Scalars only (ADR-0004).
 */
final readonly class CompetitionDetailsChanged
{
    public function __construct(
        public string $competitionId,
        public string $brandId,
        public string $eventId,
        public ?string $previousEventId,
        public string $name,
        public string $slug,
        public string $status,
        public ?string $startsAt,
        public string $at,
    ) {}
}
