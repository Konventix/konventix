<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One mode of a catalogued game; `teamSize` is GameOps' suggestion, and
 * `capabilities` what the mode offers (A2, #780): the discipline editor
 * reads them instead of the engine string.
 */
#[TypeScript]
final class GameCatalogueModeData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly int $teamSize,
        public readonly ModeCapabilities $capabilities,
    ) {}
}
