<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Illuminate\Support\Facades\DB;
use Konventix\Registration\Events\RegistrationPurged;
use Konventix\Resources\Models\ResourceBooking;
use Konventix\Resources\Models\ResourceClaim;
use Konventix\Resources\Models\ResourceRowReminder;

/**
 * Deletes the seating rows of a registration Registration removed for good
 * (D-CHK-06): its bookings, its seat claims and the row reminders hung on
 * those claims (claim reduction receipts cascade with the claim).
 *
 * `ReleaseBookingsOnRegistrationCancelled` already moved every booking and
 * claim to a released state when the cart hold ended the registration, so
 * nothing here holds a seat; this only removes the leftover history that
 * would otherwise point at an id that no longer exists. Registrations that
 * were ever confirmed are never purged, so no placed guest or admission-bound
 * booking is affected. Deleting needs no `ResourceBooking*` event: the units
 * were announced as released when the booking was.
 *
 * Ungated, like the release listeners. The `Registration\Events\` import is
 * the sanctioned exception (ADR-0004).
 */
final class RemoveSeatingOnRegistrationPurged
{
    public function handle(RegistrationPurged $event): void
    {
        DB::transaction(function () use ($event): void {
            $claimIds = ResourceClaim::withoutBrandScope()
                ->where('registration_id', $event->registrationId)
                ->pluck('id');

            if ($claimIds->isNotEmpty()) {
                ResourceRowReminder::withoutBrandScope()->whereIn('claim_id', $claimIds)->delete();
            }

            ResourceBooking::withoutBrandScope()
                ->where('registration_id', $event->registrationId)
                ->delete();

            ResourceClaim::withoutBrandScope()
                ->where('registration_id', $event->registrationId)
                ->delete();
        });
    }
}
