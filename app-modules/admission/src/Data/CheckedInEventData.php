<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One running event on the "Heute eingecheckt" card (#515): guests checked in
 * on the current event day (however often they went out again) against the
 * guest tickets — crew and revoked tickets are neither.
 */
#[TypeScript]
final class CheckedInEventData extends Data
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
