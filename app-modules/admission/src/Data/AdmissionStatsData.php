<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The admission figures of one event (ADR-0029): tickets per lifecycle state
 * (every state present), their total, and "checked in of issued" for the
 * guests' tickets on the door's current day. The event dashboard card and the
 * token API read this one shape.
 */
#[TypeScript]
final class AdmissionStatsData extends Data
{
    public function __construct(
        /** @var array<string, int> */
        #[LiteralTypeScriptType('Record<string, number>')]
        public readonly array $counts,
        public readonly int $total,
        public readonly int $checkedIn,
        public readonly int $issuedGuests,
    ) {}
}
