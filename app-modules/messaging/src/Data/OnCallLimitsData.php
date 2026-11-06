<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The size limits the roster form enforces.
 */
#[TypeScript]
final class OnCallLimitsData extends Data
{
    public function __construct(
        public readonly int $maxSlots,
        public readonly int $maxPeople,
    ) {}
}
