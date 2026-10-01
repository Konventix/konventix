<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * How many brands offer a catalogue theme and how many wear it by default —
 * the two reasons it cannot be deleted (spec §4).
 */
#[TypeScript]
final class ThemeUsageData extends Data
{
    public function __construct(
        public int $offeredBy,
        public int $defaultFor,
    ) {}
}
