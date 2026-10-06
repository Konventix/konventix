<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One "what moved" line of a merge report (#285); `what` is an English label the page translates. */
#[TypeScript]
final class AccountMergeMoveData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly string $what,
        public readonly int $count,
    ) {}
}
