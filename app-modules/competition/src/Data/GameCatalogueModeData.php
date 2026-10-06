<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One mode of a catalogued game; `teamSize` is GameOps' suggestion.
 */
#[TypeScript]
final class GameCatalogueModeData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly int $teamSize,
    ) {}
}
