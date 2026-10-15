<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One person in a stage as the settings page shows them. `name` and `email`
 * are null for a deleted account; `lacksAccess` names the places (brands and
 * the console) whose requests this person cannot open.
 */
#[TypeScript]
final class EscalationMemberData extends Data
{
    /**
     * @param  list<string>  $lacksAccess
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $name,
        public readonly ?string $email,
        public readonly array $lacksAccess,
    ) {}
}
