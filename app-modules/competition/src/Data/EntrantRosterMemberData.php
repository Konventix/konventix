<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One seat of a roster on the console's Entrants page: the person's handle
 * for display, never an account name (ADR-0065).
 */
#[TypeScript]
final class EntrantRosterMemberData extends Data
{
    public function __construct(
        public readonly string $userId,
        public readonly string $displayName,
    ) {}
}
