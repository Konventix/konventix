<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The roster's summary strip, over the whole event regardless of filters:
 * published, not cancelled shifts, their accepted and required headcount,
 * the offers still waiting for an answer, and the viewer's next shift.
 */
#[TypeScript]
final class RosterSummaryData extends Data
{
    public function __construct(
        public readonly int $publishedShifts,
        public readonly int $filled,
        public readonly int $required,
        public readonly int $openOffers,
        public readonly ?RosterNextShiftData $nextShift,
    ) {}
}
