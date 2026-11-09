<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the visitor gets at the entrance, on the ticket page (#759, D-BDG-15):
 * a label or not, the A6 from the entrance printer, from the batch, or to be
 * printed by the visitor, and the download link where the rules allow it.
 */
#[TypeScript]
final class TicketHandoutData extends Data
{
    public function __construct(
        public readonly bool $label,
        #[LiteralTypeScriptType("'printer' | 'batch' | 'download' | 'none'")]
        public readonly string $a6,
        public readonly ?string $downloadUrl,
    ) {}
}
