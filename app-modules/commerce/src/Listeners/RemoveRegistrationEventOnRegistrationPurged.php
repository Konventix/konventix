<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Commerce\Models\RegistrationEvent;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * Drops the registration-to-event link (`commerce_registration_events`,
 * #359) of a registration Registration deleted for good (D-CHK-06).
 *
 * Only this read model: orders, payments and invoices are Commerce's own
 * records and `PurgeAbandonedCheckouts` decides what of them may go — money
 * that was received, an invoice or a credit note keep their order. If such
 * an order outlives its registration it merely loses the link to the event,
 * which is the cost of the registration no longer existing.
 *
 * The `Registration\Events\` import is the sanctioned exception (ADR-0004).
 */
final class RemoveRegistrationEventOnRegistrationPurged
{
    public function handle(RegistrationPurged $event): void
    {
        RegistrationEvent::withoutBrandScope()
            ->where('registration_id', $event->registrationId)
            ->delete();
    }
}
