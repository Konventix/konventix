<?php

declare(strict_types=1);

namespace Konventix\GameOps\Events;

/**
 * TMT2 reported `MATCH_END` for a live session (spec §5.3, D-GOP-12). A
 * report, not the result: Competition decides what becomes the record
 * (ADR-0012). Scores are maps won per entrant ULID; `maps` the finished maps
 * with their round scores.
 */
final readonly class MatchSessionResultReported
{
    /**
     * @param  array<string, int>  $scores
     * @param  list<array{name: string, scores: array<string, int>}>  $maps
     */
    public function __construct(
        public string $matchSessionId,
        public string $competitionMatchId,
        public string $brandId,
        public array $scores,
        public ?string $winnerEntrantId,
        public array $maps,
        public string $reportedAt,
    ) {}
}
