<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

/**
 * A ticket lock was written (D-ADM-08, ADR-0085): from now on the
 * admission's holder cannot change until the lock is released or the
 * admission is revoked. Emitted by `Actions\LockAdmission` after commit,
 * once per lock — a repeated request for the same admission, origin and
 * reference is the same lock and emits nothing.
 *
 * For read models (a "locked" flag next to a ticket) and the metrics
 * recorder. Scalars only (ADR-0004).
 */
final readonly class AdmissionLocked
{
    public function __construct(
        public string $lockId,
        public string $admissionId,
        public string $eventId,
        public string $brandId,
        public string $holderUserId,
        public string $originModule,
        public string $reason,
        public string $referenceId,
        public string $lockedAt,
    ) {}
}
