<?php

declare(strict_types=1);

namespace Konventix\Support\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One role a stage can name, with its access warning: where the operator's
 * brands lack it, where it does not grant viewing requests, and how many
 * people hold it. Brand names, not ids.
 */
#[TypeScript]
final class EscalationRoleData extends Data
{
    /**
     * @param  list<string>  $presentOn
     * @param  list<string>  $missingOn
     * @param  list<string>  $lacksAccess
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly array $presentOn,
        public readonly array $missingOn,
        public readonly array $lacksAccess,
        public readonly int $holderCount,
    ) {}
}
