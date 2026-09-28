<?php

declare(strict_types=1);

namespace Konventix\Staffing\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person on the public crew section (#130). A handle and the name they
 * chose to show, never an address (ADR-0065); only people who allow being
 * listed get this far. `onDutyNow` is true while one of their published
 * shifts of the event is running.
 */
#[TypeScript]
final class CrewMemberData extends Data
{
    public function __construct(
        public readonly string $handle,
        public readonly string $displayName,
        public readonly ?string $avatarUrl,
        public readonly bool $onDutyNow,
    ) {}
}
