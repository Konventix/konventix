<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One stage in the public page's switcher: a competition with several stages
 * (group stage plus playoffs, a Grand Prix over three rounds) shows one at a
 * time, the running one by default. `started` is false for a stage that is
 * still waiting for the one before it.
 */
#[TypeScript]
final class PublicStageData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $format,
        public readonly int $sequence,
        public readonly bool $current,
        public readonly bool $started,
    ) {}
}
