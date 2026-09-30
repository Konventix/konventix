<?php

declare(strict_types=1);

namespace Konventix\Admission\Events;

use Konventix\Compliance\Audit\AuditableEvent;
use Konventix\Compliance\Audit\AuditEntry;

/**
 * A door check-in was undone (entrance PWA design §5.4, D-ENT-06). Raised by
 * `Actions\CancelCheckIn` through `DB::afterCommit()`, so it never announces a
 * cancellation that rolled back.
 *
 * `remainsCheckedIn` says whether the admission still has a standing `in` row
 * (another device's, or an earlier day's). Consumers that projected
 * `AdmissionCheckedIn` per admission — Commerce's refund block, Competition's
 * door presence — undo their projection only when it is false. Admission's own
 * presence recomputes per person from the remaining rows and does not read it.
 *
 * Auditable: letting someone in and taking it back is worth a trail. The actor
 * is the crew member named on the device when there is one; the device is in
 * the context. Payload is scalars/ULIDs only (ADR-0004).
 */
final readonly class AdmissionCheckInCancelled implements AuditableEvent
{
    public function __construct(
        public string $checkInId,
        public string $admissionId,
        public ?string $registrationId,
        public string $eventId,
        public string $brandId,
        public ?string $deviceId,
        public ?string $operatorUserId,
        public bool $remainsCheckedIn,
        public string $scannedAt,
        public string $cancelledAt,
    ) {}

    public function auditEntry(): AuditEntry
    {
        return new AuditEntry(
            action: 'admission.check-in-cancelled',
            subjectId: $this->admissionId,
            brandId: $this->brandId,
            actorUserId: $this->operatorUserId,
            context: [
                'check_in_id' => $this->checkInId,
                'device_id' => $this->deviceId,
                'remains_checked_in' => $this->remainsCheckedIn,
            ],
        );
    }
}
