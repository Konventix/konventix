<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One stage of a type's default chain, in words, for the chains page while
 * an operator has configured none (D-ESC-08, D-NTF-06): when it fires and
 * whom it means.
 */
#[TypeScript]
final class DefaultChainStageData extends Data
{
    /**
     * @param  list<string>  $targets
     */
    public function __construct(
        public readonly int $position,
        public readonly int $delayMinutes,
        public readonly bool $pauseAtNight,
        public readonly array $targets,
        public readonly bool $brandOnly,
    ) {}
}
