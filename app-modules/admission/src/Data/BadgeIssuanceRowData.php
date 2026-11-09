<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One line of a ticket's badge ledger as the console shows it (#759, D-BDG-25):
 * what was handed out, the way, when, and whether it repeats an earlier one of
 * the same medium. No names: the ledger says what happened, not to whom.
 */
#[TypeScript]
final class BadgeIssuanceRowData extends Data
{
    public function __construct(
        public readonly string $id,
        #[LiteralTypeScriptType("'label' | 'a6'")]
        public readonly string $medium,
        #[LiteralTypeScriptType("'entrance' | 'console' | 'batch' | 'download' | null")]
        public readonly ?string $route,
        public readonly bool $reprint,
        public readonly string $issuedAt,
    ) {}
}
