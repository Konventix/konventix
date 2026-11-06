<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Illuminate\Support\Collection;
use Konventix\Commerce\Models\IssuedAdmission;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** One ticket Admission issued for a booked order, as the desk's poll reads it. */
#[TypeScript]
final class PosTicketData extends Data
{
    public function __construct(
        public readonly string $reference,
        /** ISO 8601 instant. */
        public readonly string $issuedAt,
    ) {}

    /**
     * @param  Collection<int, IssuedAdmission>  $admissions
     * @return list<self>
     */
    public static function ofAdmissions(Collection $admissions): array
    {
        return array_values($admissions->map(static fn (IssuedAdmission $admission): self => new self(
            reference: $admission->ticket_reference,
            issuedAt: $admission->issued_at->toIso8601String(),
        ))->all());
    }
}
