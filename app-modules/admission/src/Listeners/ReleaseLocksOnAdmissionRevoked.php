<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\ReleaseLocksOfRevokedAdmission;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * A revoked admission releases its locks (D-ADM-08, ADR-0085): every
 * revocation path — cancellation, quantity reduction, refund, crew release
 * — emits `AdmissionRevoked`, so this one listener is what makes all of
 * them "not refused, but releasing". Registered in
 * `AdmissionServiceProvider::registerListeners()`.
 *
 * **Synchronous**: `RevokeAdmissionsForRegistration` and
 * `RevokeUnitsForRegistration` raise the event inside their transaction,
 * so the lock rows go in the same commit as the revocation, and the
 * `AdmissionUnlocked` they produce is dispatched after it — a rolled-back
 * cancellation releases nothing. `RevokeCrewAdmission` raises it after its
 * commit; the release then runs in a transaction of its own.
 *
 * Dispatched as `admission:release-locks` (ADR-0015 step 2, §3.4).
 */
final class ReleaseLocksOnAdmissionRevoked
{
    public function handle(AdmissionRevoked $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('admission:release-locks'))->dispatch(
            ReleaseLocksOfRevokedAdmission::class,
            admissionId: $event->admissionId,
            revocationReasonCode: $event->reasonCode,
        );
    }
}
