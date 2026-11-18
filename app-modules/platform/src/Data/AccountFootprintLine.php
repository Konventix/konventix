<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One counted line on the console's account page (#800): the kind of record,
 * its label and how many the account has in the viewer's reach.
 */
#[TypeScript]
final class AccountFootprintLine extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int $count,
    ) {}
}
