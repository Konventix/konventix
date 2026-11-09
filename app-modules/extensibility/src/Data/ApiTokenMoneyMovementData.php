<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Data;

use Konventix\Extensibility\Models\ApiTokenMoneyMovement;
use Konventix\Platform\Money\Cents;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** A movement of a token's money whose outcome is unknown and waits for a person (#749). */
#[TypeScript]
final class ApiTokenMoneyMovementData extends Data
{
    public function __construct(
        public readonly string $id,
        /** What the token tried, e.g. `commerce.refund`. */
        public readonly string $action,
        /** The kind and the id of the thing it was about, e.g. `order` and its id. */
        public readonly string $subjectKind,
        public readonly string $subjectRef,
        /** Decimal string, e.g. '50.00'. */
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $createdAt,
    ) {}

    public static function ofModel(ApiTokenMoneyMovement $row): self
    {
        return new self(
            id: (string) $row->getKey(),
            action: $row->action,
            subjectKind: $row->subject_kind,
            subjectRef: $row->subject_ref,
            amount: Cents::format($row->amount_cents),
            currency: $row->currency,
            createdAt: $row->created_at?->toIso8601String() ?? '',
        );
    }
}
