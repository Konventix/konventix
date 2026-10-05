<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * A session landed on the desk (spec §5.3, D-GOP-13). `reason` is a
 * `FailureReason` value; Competition flags the match and shows why.
 */
final readonly class MatchSessionFailed
{
    public function __construct(
        public string $matchSessionId,
        public string $competitionMatchId,
        public string $brandId,
        public string $reason,
        public string $failedAt,
    ) {}
}
