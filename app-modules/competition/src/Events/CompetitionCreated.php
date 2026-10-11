<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * A competition was created — always as a draft (design §4) — and the
 * transaction committed (competition sponsors and prizes design §3, R1).
 *
 * Not an announcement to the public: nothing is visible yet. It exists for
 * read models that need every competition from its first moment, because a
 * console page of theirs is reachable before publication — Sponsoring's
 * Competition › Sponsors is the first. `CompetitionDetailsChanged` keeps
 * such a read model current from here on, drafts included; the lifecycle
 * events move its status; `competition:announce-competitions` is the
 * backfill.
 *
 * Payload is ULIDs and scalars only (ADR-0004); `at` is ISO-8601.
 */
final readonly class CompetitionCreated
{
    public function __construct(
        public string $competitionId,
        public string $eventId,
        public string $disciplineId,
        public string $brandId,
        public string $name,
        public string $slug,
        public string $status,
        public string $at,
    ) {}
}
