<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * The server accepts players and TMT2 runs the match (spec §5.3). The one
 * sanctioned path for the join password (ruling 2026-09-22): Competition
 * stores it encrypted and shows it to the match's roster only. The RCON
 * password never leaves GameOps.
 */
final readonly class MatchSessionLive
{
    public function __construct(
        public string $matchSessionId,
        public string $competitionMatchId,
        public string $brandId,
        public string $deploymentId,
        public string $connectHost,
        public int $connectPort,
        public ?int $tvPort,
        public ?string $serverPassword,
        public string $startedAt,
    ) {}
}
