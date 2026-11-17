<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A person a chain stage or a notice group names, with the places (the
 * console, the operator's brands) where they could not see the type's
 * subjects (D-ESC-09) — the warning shown next to the name.
 */
#[TypeScript]
final class ChainMemberData extends Data
{
    /**
     * @param  list<string>  $lacksAccess
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly ?string $username,
        public readonly array $lacksAccess,
    ) {}
}
