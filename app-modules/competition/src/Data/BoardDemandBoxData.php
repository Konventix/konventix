<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Konventix\Competition\Enums\PauseKind;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One box of the demand and collision rows (board design §5.4, §7.2). */
#[TypeScript]
final class BoardDemandBoxData extends Data
{
    public function __construct(
        public readonly string $startsAt,
        public readonly float $demand,
        public readonly float $collision,
        public readonly float $collisionFactor,
        public readonly ?PauseKind $pause,
    ) {}
}
