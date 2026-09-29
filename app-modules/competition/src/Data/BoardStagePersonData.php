<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person of a block's People tab (board design §7.4): where they are
 * right now — `live` or `due` in another competition, else `free` — and how
 * many of this block's open matches wait on their team.
 */
#[TypeScript]
final class BoardStagePersonData extends Data
{
    public function __construct(
        public readonly string $userId,
        public readonly string $name,
        public readonly string $entrantId,
        public readonly string $teamName,
        public readonly string $whereabouts,
        public readonly ?string $whereCompetitionName,
        public readonly int $holdsUp,
    ) {}
}
