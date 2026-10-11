<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Support\Facades\Date;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Commerce\Models\IssuedAdmission;

/**
 * Feeds Commerce's issued-admission read model (#360, ADR-0004). Registered
 * in `CommerceServiceProvider::registerListeners()`.
 *
 * Idempotent upsert keyed by (brand, admission): a redelivery or the
 * `admission:announce-ownership` backfill changes nothing. A crew admission
 * (null registration id) has no commercial act behind it and is skipped.
 * `AdmissionOwnershipAnnounced` is a projection-only event, so listening to
 * it never double counts anything; an announcement of a revoked or expired
 * admission removes the row.
 */
final class ProjectIssuedAdmission
{
    public function handleIssued(AdmissionIssued $event): void
    {
        if ($event->registrationId === null || $event->ticketReference === null) {
            return;
        }

        $this->upsert($event->brandId, $event->admissionId, $event->registrationId, $event->ticketReference, $event->issuedAt);
    }

    public function handleAnnounced(AdmissionOwnershipAnnounced $event): void
    {
        if ($event->registrationId === null || $event->ticketReference === null || $event->issuedAt === null) {
            return;
        }

        if (in_array($event->state, ['revoked', 'expired'], true)) {
            $this->remove($event->brandId, $event->admissionId);

            return;
        }

        $this->upsert($event->brandId, $event->admissionId, $event->registrationId, $event->ticketReference, $event->issuedAt);
    }

    public function handleRevoked(AdmissionRevoked $event): void
    {
        $this->remove($event->brandId, $event->admissionId);
    }

    private function upsert(string $brandId, string $admissionId, string $registrationId, string $ticketReference, string $issuedAt): void
    {
        $row = IssuedAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->first() ?? new IssuedAdmission;

        $row->fill([
            'admission_id' => $admissionId,
            'registration_id' => $registrationId,
            'ticket_reference' => $ticketReference,
            'issued_at' => Date::parse($issuedAt),
        ]);
        // brand_id from the payload, not ambient context (ADR-0010).
        $row->forceFill(['brand_id' => $brandId])->save();
    }

    private function remove(string $brandId, string $admissionId): void
    {
        IssuedAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->delete();
    }
}
