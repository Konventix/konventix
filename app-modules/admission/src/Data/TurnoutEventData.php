<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One ended event on the turnout card (#515): guests who came against guest tickets. */
#[TypeScript]
final class TurnoutEventData extends Data
{
    public function __construct(
        public readonly string $brandId,
        public readonly string $brandName,
        public readonly string $eventId,
        public readonly string $eventName,
        public readonly int $checkedIn,
        public readonly int $guestTickets,
    ) {}
}
