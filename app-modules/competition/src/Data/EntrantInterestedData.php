<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person on the list the console's fill-up picks from (design §5.3):
 * the account to add, the name to show and the line they wrote.
 */
#[TypeScript]
final class EntrantInterestedData extends Data
{
    public function __construct(
        public readonly string $userId,
        public readonly string $displayName,
        public readonly ?string $note,
    ) {}
}
