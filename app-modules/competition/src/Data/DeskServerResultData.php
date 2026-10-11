<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A game-server result waiting for the desk (spec A8): which match, what
 * the server said by slot position, and since when the desk has it.
 * `reportId` is posted back by confirm and reject, so an action on a stale
 * row is refused rather than applied to a newer result.
 */
#[TypeScript]
final class DeskServerResultData extends Data
{
    /**
     * @param  array<int, int|null>  $scores
     * @param  list<string>  $sides  team names in slot order
     */
    public function __construct(
        public readonly string $matchId,
        public readonly string $reportId,
        public readonly ?string $bracket,
        public readonly int $round,
        public readonly int $position,
        public readonly array $scores,
        public readonly string $reportedAt,
        public readonly string $escalatedAt,
        public readonly ?string $stageName = null,
        public readonly array $sides = [],
        public readonly bool $disputed = false,
        public readonly ?string $winnerName = null,
    ) {}
}
