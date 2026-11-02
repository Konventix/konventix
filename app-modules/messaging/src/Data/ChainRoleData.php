<?php

declare(strict_types=1);

namespace Konventix\Messaging\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A role a chain stage can name (D-ESC-02): where it exists, where it does
 * not, where a holder could not see the type's subjects (D-ESC-09), and how
 * many hold it.
 */
#[TypeScript]
final class ChainRoleData extends Data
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
