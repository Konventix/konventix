<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

/**
 * A ticket lock no longer holds (ADR-0085), one event per lock, after
 * commit. `reason` is `Enums\AdmissionUnlockReason`'s backing string:
 *
 * - `released` — the origin asked (`AdmissionLockReleased`); it caused this
 *   and has nothing to do.
 * - `revoked` — the admission was revoked (cancellation, quantity
 *   reduction, refund, crew release); `revocationReasonCode` is
 *   `AdmissionRevoked::$reasonCode` (`registration_cancelled`,
 *   `registration_quantity_reduced`, `assignment_released`). Never refused:
 *   the lock is removed and the origin reacts.
 * - `refused` — `AdmissionLockRequested` named an admission that could not
 *   be locked, and no lock was written; `lockId` is null.
 *
 * On `revoked` or `refused` an origin module first asks
 * `Audience\TicketHolding::admissionIdFor()` again — the person may hold
 * another valid ticket, which it then locks — and only when that is null
 * treats its record as having lost its ticket (D-CMP-39 for Competition).
 *
 * `holderUserId` is the admission's holder at the time (null only for a
 * refused request on an unknown or holder-less admission). Scalars only
 * (ADR-0004).
 */
final readonly class AdmissionUnlocked
{
    public function __construct(
        public ?string $lockId,
        public string $admissionId,
        public string $eventId,
        public string $brandId,
        public ?string $holderUserId,
        public string $originModule,
        public string $lockReason,
        public string $referenceId,
        public string $reason,
        public ?string $revocationReasonCode,
        public string $unlockedAt,
    ) {}
}
