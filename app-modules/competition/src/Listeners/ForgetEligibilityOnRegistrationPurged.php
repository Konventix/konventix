<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Konventix\Competition\Models\EligibleRegistration;
use Konventix\Registration\Events\RegistrationPurged;

/**
 * Deletes the entry-eligibility row of a registration Registration removed
 * for good (D-CHK-06). Such a registration was never confirmed, so the row
 * grants nothing and no entrant can lean on it; it only has to go so no id
 * outlives its registration.
 *
 * Deliberately not gated on Pennant, like the rest of this projection
 * (`ProjectEligibilityOnRegistrationEvents`). A `Registration\Events\`
 * import is the sanctioned cross-module dependency (ADR-0004).
 */
final class ForgetEligibilityOnRegistrationPurged
{
    public function handle(RegistrationPurged $event): void
    {
        EligibleRegistration::withoutBrandScope()
            ->where('registration_id', $event->registrationId)
            ->delete();
    }
}
