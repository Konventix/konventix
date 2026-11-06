<?php

declare(strict_types=1);

namespace Konventix\Registration\Listeners;

use Konventix\Admission\Events\AdmissionHolderAssigned;
use Konventix\Admission\Events\AdmissionHolderUnassigned;
use Konventix\Admission\Events\AdmissionIssued;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Registration\Models\HeldTicket;

/**
 * Keeps `registration_held_tickets` current (#682): which live ticket of which
 * registration is held by whom. "Who is coming" counts every live ticket and
 * names the people holding one (ADR-0064 amendment); the tickets are
 * Admission's, so they arrive on its public events (ADR-0004; the
 * `Konventix\Admission\Events\` imports are the sanctioned exception).
 *
 * Every handler is an upsert or a delete on the admission's own ULID, so a
 * redelivery, a replay and `admission:announce-ownership` converge on the same
 * rows in any order. A crew admission (no registration) is skipped: the crew
 * has its own public section. A revoked or expired admission has no row.
 *
 * Deliberately ungated: it must be filled before a brand switches the list on.
 * Registered in `RegistrationServiceProvider`; modular's event discovery is
 * off (.ai/rules/listeners.md). No constructor dependencies.
 */
final class ProjectHeldTicket
{
    public function handleIssued(AdmissionIssued $event): void
    {
        if ($event->registrationId === null) {
            return;
        }

        $this->upsert($event->admissionId, $event->brandId, $event->eventId, $event->registrationId, $event->holderUserId);
    }

    public function handleHolderAssigned(AdmissionHolderAssigned $event): void
    {
        $this->upsert($event->admissionId, $event->brandId, $event->eventId, $event->registrationId, $event->holderUserId);
    }

    public function handleHolderUnassigned(AdmissionHolderUnassigned $event): void
    {
        if ($event->registrationId === null) {
            return;
        }

        $this->upsert($event->admissionId, $event->brandId, $event->eventId, $event->registrationId, null);
    }

    public function handleRevoked(AdmissionRevoked $event): void
    {
        $this->remove($event->brandId, $event->admissionId);
    }

    /**
     * The backfill: the only way a ticket that predates this table enters it
     * (the migration copies the ones it finds; this repairs drift).
     */
    public function handleOwnershipAnnounced(AdmissionOwnershipAnnounced $event): void
    {
        if ($event->registrationId === null) {
            return;
        }

        if (! in_array($event->state, ['issued', 'assigned'], true)) {
            $this->remove($event->brandId, $event->admissionId);

            return;
        }

        $this->upsert($event->admissionId, $event->brandId, $event->eventId, $event->registrationId, $event->holderUserId);
    }

    /**
     * `brand_id` comes from the payload through `forceFill()`, never from
     * ambient context: this runs off any host (ADR-0010).
     */
    private function upsert(string $admissionId, string $brandId, string $eventId, string $registrationId, ?string $holderUserId): void
    {
        $row = HeldTicket::withoutBrandScope()->whereKey($admissionId)->first() ?? new HeldTicket;

        $row->forceFill([
            'admission_id' => $admissionId,
            'brand_id' => $brandId,
            'event_id' => $eventId,
            'registration_id' => $registrationId,
            'holder_user_id' => $holderUserId,
        ])->save();
    }

    private function remove(string $brandId, string $admissionId): void
    {
        HeldTicket::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($admissionId)
            ->delete();
    }
}
