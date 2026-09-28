<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The viewer's next accepted shift, for the roster's summary strip.
 * `startsAt` carries the event's UTC offset like `RosterShiftData`.
 */
#[TypeScript]
final class RosterNextShiftData extends Data
{
    public function __construct(
        public readonly string $title,
        public readonly string $teamName,
        public readonly string $startsAt,
    ) {}
}
