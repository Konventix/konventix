<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Interactions;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The answer to a like or unlike: the new count and whether the viewer now
 * likes the target.
 */
#[TypeScript]
final class ReactionStateData extends Data
{
    public function __construct(
        public readonly int $count,
        public readonly bool $reacted,
    ) {}
}
