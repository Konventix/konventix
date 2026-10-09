<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Illuminate\Support\Facades\Date;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Commerce\Models\CheckedInAdmission;

/**
 * Feeds Commerce's check-in read model (ADR-0037, D-COM-15). Registered in
 * `CommerceServiceProvider::registerListeners()`.
 *
 * `Konventix\Admission\Events\AdmissionCheckedIn` is imported from the
 * `Events\` sub-namespace — the one sanctioned cross-module dependency
 * (ADR-0004). This listener is the *entire* reason Commerce can answer "was
 * this registration used?" without touching Admission's tables, which
 * D-COM-15 forbids outright.
 *
 * Only the `in` direction counts. A check-out means the person was inside,
 * which the matching check-in already recorded; treating it as a second
 * signal would add nothing and would double-handle every exit.
 *
 * A null `registrationId` is a crew badge (D-STF-01, #333): nobody bought it,
 * so there is no refund for a check-in to block, and nothing is projected.
 *
 * **Keeps the earliest check-in, not the latest.** The projection has to
 * converge under replay and out-of-order delivery (an offline device can
 * reconcile hours late, ADR-0033), so a second event for the same admission
 * is idempotent rather than overwriting with a later timestamp. Whether a
 * refund is blocked never depends on *which* scan arrived first.
 */
final class ProjectCheckInOnAdmissionCheckedIn
{
    public function handle(AdmissionCheckedIn $event): void
    {
        if ($event->direction !== 'in' || $event->registrationId === null) {
            return;
        }

        $scanned = Date::parse($event->scannedAt);

        $existing = CheckedInAdmission::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('admission_id', $event->admissionId)
            ->first();

        if ($existing !== null) {
            if ($scanned->lessThan($existing->first_checked_in_at)) {
                $existing->forceFill(['first_checked_in_at' => $scanned])->save();
            }

            return;
        }

        $row = new CheckedInAdmission([
            'admission_id' => $event->admissionId,
            'registration_id' => $event->registrationId,
            'first_checked_in_at' => $scanned,
        ]);
        // brand_id from the payload, not ambient context (ADR-0010).
        $row->forceFill(['brand_id' => $event->brandId])->save();
    }
}
