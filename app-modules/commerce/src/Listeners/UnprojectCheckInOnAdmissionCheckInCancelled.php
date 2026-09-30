<?php

declare(strict_types=1);

namespace Konventix\Commerce\Listeners;

use Konventix\Admission\Events\AdmissionCheckInCancelled;
use Konventix\Commerce\Models\CheckedInAdmission;

/**
 * The reverse of `ProjectCheckInOnAdmissionCheckedIn`: a door check-in was
 * undone (D-ENT-06), and when nothing else backs the entry the admission no
 * longer blocks a refund (ADR-0037, D-COM-15). Driven by the event's
 * `remainsCheckedIn`, never by a read of Admission's tables.
 */
final class UnprojectCheckInOnAdmissionCheckInCancelled
{
    public function handle(AdmissionCheckInCancelled $event): void
    {
        if ($event->remainsCheckedIn) {
            return;
        }

        CheckedInAdmission::withoutBrandScope()
            ->where('brand_id', $event->brandId)
            ->where('admission_id', $event->admissionId)
            ->delete();
    }
}
