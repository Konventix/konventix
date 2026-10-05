<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * The next handler sign after `SessionUnhealthy`: the badge goes away.
 */
final readonly class SessionRecovered
{
    public function __construct(
        public string $matchSessionId,
        public string $competitionMatchId,
        public string $brandId,
        public string $recoveredAt,
    ) {}
}
