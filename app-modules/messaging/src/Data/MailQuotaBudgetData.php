<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One sending budget on the dashboard's mail card (#504): its key (a brand
 * id, or `default` for the shared one), what to call it, which of the
 * selected brands send through it, and the hour and day used against their
 * limits. `timezone` is the budget's day (UTC for the shared one).
 */
#[TypeScript]
final class MailQuotaBudgetData extends Data
{
    /**
     * @param  array<int, string>  $brandNames
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $shared,
        /** @var array<int, string> */
        public readonly array $brandNames,
        public readonly int $hourUsed,
        public readonly int $hourLimit,
        public readonly int $dayUsed,
        public readonly int $dayLimit,
        public readonly string $timezone,
    ) {}
}
