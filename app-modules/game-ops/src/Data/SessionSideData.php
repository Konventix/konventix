<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One side of a session with its Steam coverage (spec §11): how many roster
 * members there are and how many have Steam linked. Counts only — never the
 * account ids, never the members' names.
 */
#[TypeScript]
final class SessionSideData extends Data
{
    public function __construct(
        public readonly string $entrantId,
        public readonly string $name,
        public readonly int $members,
        public readonly int $linked,
    ) {}
}
