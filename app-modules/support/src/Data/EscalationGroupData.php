<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One escalation group as the settings page shows it: its name and the
 * people in it, with the same deleted-account and access warnings as stage
 * members.
 */
#[TypeScript]
final class EscalationGroupData extends Data
{
    /**
     * @param  list<EscalationMemberData>  $members
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly array $members,
    ) {}
}
