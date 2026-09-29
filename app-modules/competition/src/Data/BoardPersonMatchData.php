<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\MatchState;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One open match of a person in the lens (board design §5.3). `playable`: its round is the current round of its stage. */
#[TypeScript]
final class BoardPersonMatchData extends Data
{
    public function __construct(
        public readonly string $matchId,
        public readonly string $competitionId,
        public readonly string $competitionName,
        public readonly string $stageId,
        public readonly string $roundKey,
        public readonly ?string $bracket,
        public readonly int $round,
        public readonly string $opponentName,
        public readonly MatchState $state,
        public readonly ?string $scheduledAt,
        public readonly bool $playable,
    ) {}

    public function withOpponent(string $opponentName): self
    {
        return new self(
            $this->matchId, $this->competitionId, $this->competitionName, $this->stageId, $this->roundKey,
            $this->bracket, $this->round, $opponentName, $this->state, $this->scheduledAt, $this->playable,
        );
    }
}
