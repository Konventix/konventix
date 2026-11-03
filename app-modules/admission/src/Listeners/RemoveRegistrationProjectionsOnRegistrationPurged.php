<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Models\AdmissionRegistrationSeat;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * Drops Admission's two read models of a registration Registration deleted
 * for good (D-CHK-06): the summary (`admission_registration_summaries`) and
 * the seats it held without a ticket (`admission_registration_seats`).
 *
 * Admissions, check-ins and locks are untouched on purpose. They are the
 * module's own records, not projections, and a purged registration never
 * issued one: Registration only purges what was never confirmed, and
 * `RegistrationConfirmed` is the sole trigger for issuing.
 *
 * The `Registration\Events\` import is the sanctioned exception (ADR-0004).
 */
final class RemoveRegistrationProjectionsOnRegistrationPurged
{
    public function handle(RegistrationPurged $event): void
    {
        RegistrationSummary::withoutBrandScope()
            ->where('registration_id', $event->registrationId)
            ->delete();

        AdmissionRegistrationSeat::withoutBrandScope()
            ->where('registration_id', $event->registrationId)
            ->delete();
    }
}
