<?php

declare(strict_types=1);

namespace Konventix\Competition\Events;

/**
 * An announced match is off (GameOps design §9.3, D-GOP-11): the retraction
 * of `MatchScheduled`. GameOps releases whatever it set up for the match.
 *
 * Emitted after commit, once per announcement, and only for a match whose
 * `announced_at` is set — which it clears. On a void it goes out **before**
 * the new `MatchScheduled`, so whatever ran for the old pairing ends and a
 * fresh cycle starts. `reason` is a `MatchCancellationReason` value.
 *
 * Scalars only (ADR-0004).
 */
final readonly class MatchCancelled
{
    public function __construct(
        public string $matchId,
        public string $competitionId,
        public string $brandId,
        public string $reason,
        public string $cancelledAt,
    ) {}
}
