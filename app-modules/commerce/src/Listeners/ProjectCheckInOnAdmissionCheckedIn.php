<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Date;
use Konventix\Admission\Events\AdmissionCheckedIn;
use Konventix\Admission\Events\AdmissionOwnershipAnnounced;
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

        $this->record($event->brandId, $event->admissionId, $event->registrationId, Date::parse($event->scannedAt));
    }

    /**
     * The rebuild path (#720): `admission:announce-ownership` restates each
     * admission with its first standing scan, which `konventix:reconcile`'s
     * "check-in read model contradicts Admission" finding is repaired with.
     * Only adds or moves a row earlier, exactly like a live scan; a row for
     * an admission whose scans were all cancelled is {@see UnprojectCheckInOnAdmissionCheckInCancelled}'s
     * to remove and is not touched here.
     */
    public function handleOwnershipAnnounced(AdmissionOwnershipAnnounced $event): void
    {
        if ($event->firstCheckedInAt === null || $event->registrationId === null) {
            return;
        }

        $this->record($event->brandId, $event->admissionId, $event->registrationId, Date::parse($event->firstCheckedInAt));
    }

    private function record(string $brandId, string $admissionId, string $registrationId, CarbonInterface $scanned): void
    {

        $existing = CheckedInAdmission::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('admission_id', $admissionId)
            ->first();

        if ($existing !== null) {
            if ($scanned->lessThan($existing->first_checked_in_at)) {
                $existing->forceFill(['first_checked_in_at' => $scanned])->save();
            }

            return;
        }

        $row = new CheckedInAdmission([
            'admission_id' => $admissionId,
            'registration_id' => $registrationId,
            'first_checked_in_at' => $scanned,
        ]);
        // brand_id from the payload, not ambient context (ADR-0010).
        $row->forceFill(['brand_id' => $brandId])->save();
    }
}
