<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One lock on a ticket as the ticket manager and the console show it
 * (D-ADM-08, ADR-0085): what holds it, in the origin module's own words
 * (`label`, read after "Locked by"), which module that is, and since when
 * (`lockedAt`, an instant).
 */
#[TypeScript]
final class AdmissionLockData extends Data
{
    public function __construct(
        public readonly string $originModule,
        public readonly string $reason,
        public readonly string $label,
        public readonly ?string $lockedAt,
    ) {}
}
