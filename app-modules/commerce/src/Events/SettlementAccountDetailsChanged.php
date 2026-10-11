<?php

declare(strict_types=1);

namespace Konventix\Commerce\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * An operator corrected a deferred settlement account's details in the
 * console (#372). Bank details decide where payers send money, so a change
 * is worth a trail: who, when, which account — and the IBAN before and
 * after, masked to its last four characters (the audit log is not a second
 * copy of the account number). The holder's name is recorded only as a
 * changed/unchanged flag; BIC and bank name, which name a bank and no
 * person, are recorded before and after as they are.
 *
 * Scalars only (ADR-0004). The actor is the dispatcher's ambient one.
 */
final readonly class SettlementAccountDetailsChanged implements AuditableEvent
{
    public function __construct(
        public string $settlementAccountId,
        public string $brandId,
        public string $provider,
        public ?string $oldIbanMasked,
        public ?string $newIbanMasked,
        public bool $holderChanged,
        public ?string $oldBic = null,
        public ?string $newBic = null,
        public ?string $oldBankName = null,
        public ?string $newBankName = null,
    ) {}

    /**
     * `**** 3000` for an IBAN of at least four characters, null for none.
     */
    public static function maskIban(mixed $iban): ?string
    {
        if (! is_string($iban) || $iban === '') {
            return null;
        }

        return '**** '.substr($iban, -4);
    }

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'commerce.settlement-account.details-changed',
            subjectId: $this->settlementAccountId,
            brandId: $this->brandId,
            context: [
                'provider' => $this->provider,
                'old_iban' => $this->oldIbanMasked,
                'new_iban' => $this->newIbanMasked,
                'holder_changed' => $this->holderChanged,
                // Bank identifiers are not account numbers: recorded as is.
                'old_bic' => $this->oldBic,
                'new_bic' => $this->newBic,
                'old_bank_name' => $this->oldBankName,
                'new_bank_name' => $this->newBankName,
            ],
        );
    }
}
