<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * A competition's name, slug or event changed (#332). Emitted
 * after commit by the console's update path, once per save — for a draft too
 * since 0.23.4 (`CompetitionCreated` introduced drafts to read models;
 * competition sponsors and prizes design, R1); never for an unchanged save or
 * a start move, which stays `CompetitionRescheduled`. A consumer that only
 * knows announced competitions ignores an id it has no row for, as Agenda
 * does.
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
