<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A live session gave no handler sign past the threshold (D-GOP-03).
 * A badge for the desk, never a teardown.
 */
final readonly class SessionUnhealthy
{
    public function __construct(
        public string $matchSessionId,
        public string $competitionMatchId,
        public string $brandId,
        public string $lastSeenAt,
        public string $detectedAt,
    ) {}
}
