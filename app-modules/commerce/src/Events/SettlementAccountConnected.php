<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A brand finished connecting its own PSP account (ADR-0007, SPEC.md
 * "Public contract" table) — from this moment the brand's orders settle
 * through that provider instead of `manual`.
 *
 * Payload is scalars/ULIDs only (ADR-0004) — never an Eloquent model.
 *
 * Also audited (#372): `ibanMasked` carries a bank transfer account's IBAN
 * masked to its last four characters, null for every other provider.
 */
final class SettlementAccountConnected implements AuditableEvent
{
    public function __construct(
        public readonly string $settlementAccountId,
        public readonly string $brandId,
        public readonly string $provider,
        public readonly string $connectedAt,
        public readonly ?string $ibanMasked = null,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'commerce.settlement-account.connected',
            subjectId: $this->settlementAccountId,
            brandId: $this->brandId,
            context: ['provider' => $this->provider, 'iban' => $this->ibanMasked],
        );
    }
}
