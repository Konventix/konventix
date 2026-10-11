<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One module's count of records naming a sponsor (D-CSP-08), for the
 * sponsor's edit page: `label` is an English catalog key with plural forms
 * and a `:count` placeholder, rendered with `transChoice(label, count)`.
 */
#[TypeScript]
final class SponsorUsageLineData extends Data
{
    public function __construct(
        public readonly string $label,
        public readonly int $count,
    ) {}
}
