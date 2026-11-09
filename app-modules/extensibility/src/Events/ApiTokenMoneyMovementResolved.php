<?php

declare(strict_types=1);

namespace Konventix\Extensibility\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A person settled an unclear money movement of a token by hand (#749), after
 * looking at the provider's dashboard: `paid` or `not_paid`.
 */
final readonly class ApiTokenMoneyMovementResolved implements AuditableEvent
{
    public function __construct(
        public string $tokenId,
        public string $movementId,
        public string $outcome,
        public string $movementAction,
        public string $subjectKind,
        public string $subjectRef,
        public int $amountCents,
        public string $currency,
        public ?string $brandId,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'extensibility.api-token.money-movement-resolved',
            subjectId: $this->tokenId,
            brandId: $this->brandId,
            context: [
                'movement_id' => $this->movementId,
                'outcome' => $this->outcome,
                'movement' => $this->movementAction,
                'subject_kind' => $this->subjectKind,
                'subject_ref' => $this->subjectRef,
                'amount_cents' => $this->amountCents,
                'currency' => $this->currency,
            ],
        );
    }
}
