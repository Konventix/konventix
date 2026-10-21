<?php

declare(strict_types=1);

namespace Konventix\Competition\Data\Blocks;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * An event a Competition block editor may point at: one that has
 * competitions, with whether the blocks would show it today (`listed`: the
 * tournaments are public and the event is not unlisted) so the editor can say
 * so before the page goes live.
 */
#[TypeScript]
final class CompetitionBlockEventOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly bool $listed,
        public readonly int $competitions,
    ) {}
}
