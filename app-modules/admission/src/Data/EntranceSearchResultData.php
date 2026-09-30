<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One hit of the door search (spec §5.5, D-ENT-04). This is the only place
 * an attendee's name leaves the server towards a device, and it is meant for
 * the screen: the client keeps it in a component and never persists it
 * (ADR-0033, amended 2026-09-30).
 *
 * `displayName` and `handle` are null for a ticket nobody holds yet.
 * `state` is `valid` when the core would let the ticket in right now
 * (`EvaluateAdmissionValidity`), `revoked` for anything it would refuse for
 * validity — revoked, expired or outside its window. `owedChecks` is empty
 * for a ticket that is inside (an IN is not on offer), that is not valid, or
 * outside every event day.
 */
#[TypeScript]
final class EntranceSearchResultData extends Data
{
    /**
     * @param  list<EntranceOwedCheckData>  $owedChecks
     */
    public function __construct(
        public readonly string $admissionId,
        public readonly ?string $displayName,
        public readonly ?string $handle,
        public readonly string $ticketReference,
        public readonly string $typeLabel,
        #[LiteralTypeScriptType("'valid' | 'revoked'")]
        public readonly string $state,
        public readonly bool $inside,
        #[DataCollectionOf(EntranceOwedCheckData::class)]
        public readonly array $owedChecks,
    ) {}
}
