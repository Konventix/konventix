<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Models\CreditNote;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A credit note against an order; the PDF is a separate download. */
#[TypeScript]
final class CommerceOrderCreditNoteData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $number,
        public readonly string $totalGross,
        public readonly ?string $reasonCode,
        public readonly string $issuedOn,
        public readonly bool $documentReady,
    ) {}

    public static function ofNote(CreditNote $note): self
    {
        return new self(
            id: (string) $note->getKey(),
            number: $note->credit_note_number,
            totalGross: (string) $note->total_gross,
            reasonCode: $note->reason_code,
            issuedOn: $note->issued_on->toDateString(),
            documentReady: $note->document_path !== null,
        );
    }
}
