<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person on one role of the roster board (design §4.1): a live
 * assignment only — `offered` or `accepted`. Released, declined and
 * finished ones are history, not a chip.
 *
 * `displayName`/`username` come from `StafferProfile` and are null for an
 * account Staffing has no profile of yet; `mine` marks the viewer's own chip.
 */
#[TypeScript]
final class RosterAssignmentData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $userId,
        public readonly ?string $displayName,
        public readonly ?string $username,
        #[LiteralTypeScriptType("'offered' | 'accepted'")]
        public readonly string $state,
        public readonly bool $mine,
        public readonly ?string $assignedByName,
    ) {}
}
