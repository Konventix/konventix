<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One person in the participant lens (board design §5.3, D-CMP-31). */
#[TypeScript]
final class BoardPersonData extends Data
{
    /**
     * @param  list<BoardPersonMatchData>  $openMatches
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $name,
        public readonly int $load,
        public readonly int $blocks,
        public readonly ?BoardPersonMatchData $liveMatch,
        public readonly ?BoardPersonMatchData $nextUp,
        #[DataCollectionOf(BoardPersonMatchData::class)]
        public readonly array $openMatches,
    ) {}
}
