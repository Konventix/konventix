<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A game-server result waiting for the desk (spec A8): which match, what
 * the server said by slot position, and since when the desk has it.
 */
#[TypeScript]
final class DeskServerResultData extends Data
{
    /**
     * @param  array<int, int|null>  $scores
     */
    public function __construct(
        public readonly string $matchId,
        public readonly ?string $bracket,
        public readonly int $round,
        public readonly int $position,
        public readonly array $scores,
        public readonly string $reportedAt,
        public readonly string $escalatedAt,
    ) {}
}
