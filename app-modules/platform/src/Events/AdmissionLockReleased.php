<?php

declare(strict_types=1);

namespace Konventix\Platform\Events;

/**
 * A module gives up a lock it asked for with `AdmissionLockRequested`
 * (D-ADM-08, ADR-0085): its record ended — the entry was withdrawn, the
 * pickup handed over — or one person left it.
 *
 * With `admissionId` null every lock of (`originModule`, `referenceId`) on
 * the brand goes — a team entry that locked each member's ticket under one
 * reference releases them all at once; with an id only that admission's
 * lock. Releasing nothing is a no-op. Admission answers each removed lock
 * with `AdmissionUnlocked`, reason `released`.
 *
 * Dispatched after the origin's own commit; Admission's listener is
 * synchronous. Scalars only (ADR-0004).
 */
final readonly class AdmissionLockReleased
{
    public function __construct(
        public string $brandId,
        public string $originModule,
        public string $referenceId,
        public ?string $admissionId = null,
    ) {}
}
