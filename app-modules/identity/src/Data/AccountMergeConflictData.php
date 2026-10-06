<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One collision of a merge report (#285) and how it was resolved; `what` and
 * `resolution` are English labels the page translates, `detail` (when a module
 * has one, e.g. an API token's name) is data the page shows as it is.
 */
#[TypeScript]
final class AccountMergeConflictData extends Data
{
    public function __construct(
        public readonly string $module,
        public readonly string $what,
        public readonly string $resolution,
        public readonly ?string $detail = null,
    ) {}
}
