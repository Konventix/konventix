<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Where a Swiss stage stands between its rounds, for the desk's "Pair the
 * next round" button (#792): the round on the table, how many there are, and
 * when the button is off why. `reason` is a code the page words:
 * `not_drawn`, `round_open` or `last_round_played`.
 */
#[TypeScript]
final class DeskSwissData extends Data
{
    public function __construct(
        public readonly int $round,
        public readonly int $totalRounds,
        public readonly bool $canPair,
        public readonly ?string $reason,
        public readonly int $openMatches = 0,
    ) {}
}
