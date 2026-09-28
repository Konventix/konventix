<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One programme day of the roster's event, in calendar order (the order
 * replaces `sequence`).
 */
#[TypeScript]
final class RosterDayData extends Data
{
    public function __construct(
        public readonly string $dayId,
        public readonly string $date,
        public readonly ?string $label,
    ) {}
}
