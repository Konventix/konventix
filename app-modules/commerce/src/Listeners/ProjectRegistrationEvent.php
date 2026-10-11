<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Models\RegistrationEvent;
use Konventix\Registration\Events\RegistrationStandingAnnounced;
use Konventix\Registration\Events\RegistrationSubmitted;

/**
 * Feeds Commerce's registration-to-event read model (#359 ruling R7,
 * ADR-0004). Registered in `CommerceServiceProvider::registerListeners()`.
 *
 * Synchronous on purpose: `RegistrationSubmitted` is emitted before the
 * registration's settlement request or cart line exists, so the row is there
 * when the order is placed. Idempotent upsert keyed by registration; a
 * redelivery or the `registration:announce-standing` backfill changes
 * nothing. `RegistrationStandingAnnounced` is projection-only. A
 * registration never changes event (an amendment stays within its event), so
 * `RegistrationAmended` is not consumed.
 */
final class ProjectRegistrationEvent
{
    public function handleSubmitted(RegistrationSubmitted $event): void
    {
        $this->upsert($event->brandId, $event->registrationId, $event->eventId);
    }

    public function handleStandingAnnounced(RegistrationStandingAnnounced $event): void
    {
        $this->upsert($event->brandId, $event->registrationId, $event->eventId);
    }

    private function upsert(string $brandId, string $registrationId, string $eventId): void
    {
        $row = RegistrationEvent::withoutBrandScope()
            ->where('registration_id', $registrationId)
            ->first() ?? new RegistrationEvent;

        $row->fill(['registration_id' => $registrationId, 'event_id' => $eventId]);
        // brand_id from the payload, not ambient context (ADR-0010).
        $row->forceFill(['brand_id' => $brandId])->save();
    }
}
