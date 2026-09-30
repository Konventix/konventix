<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One check a search result still owes, in the shape the door client's
 * `OwedCheck` (lib/checks.ts) already uses, so a check owed by the server
 * and a check owed by the device's own evaluation look the same. `source`
 * is where the answer is filed: `type` for an ADR-0066 condition of the
 * ticket, `event` for an event-wide door check (spec D-ENT-05).
 */
#[TypeScript]
final class EntranceOwedCheckData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly ?string $hint,
        #[LiteralTypeScriptType("'type' | 'event'")]
        public readonly string $source,
    ) {}
}
