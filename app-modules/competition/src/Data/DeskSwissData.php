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
 *
 * Late entry (#793): `lateEntryUntil` is the stage's limit (null when off),
 * `lateEntryOpen` whether somebody added now would still join, and
 * `lateEntryNextRound` the round they would first play in, `lateEntryReason`
 * the sentence saying why not (null while open; #797).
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
        public readonly ?int $lateEntryUntil = null,
        public readonly bool $lateEntryOpen = false,
        public readonly ?int $lateEntryNextRound = null,
        public readonly ?string $lateEntryReason = null,
    ) {}
}
