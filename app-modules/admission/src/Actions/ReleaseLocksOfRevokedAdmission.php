<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionUnlockReason;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * A revoked admission holds nothing any more (D-ADM-08, ADR-0085): every
 * lock on it is removed and announced as `AdmissionUnlocked` with reason
 * `revoked` and the revocation's own reason code, after commit, so the
 * origin modules can react (Competition's member leaves, D-CMP-39).
 *
 * This is why cancellation, quantity reduction, refunds and crew releases
 * are **never refused** by a lock: each of them ends in an `AdmissionRevoked`
 * (`RevokeAdmissionsForRegistration`, `RevokeUnitsForRegistration`,
 * `RevokeCrewAdmission`), and `Listeners\ReleaseLocksOnAdmissionRevoked`
 * brings it here. Any future revocation path that emits that event gets the
 * release for free. An admission kept because it was checked in is not
 * revoked, so its locks stay.
 *
 * Idempotent: a second call finds no rows and says nothing.
 *
 * ADR-0015 step 2 (R7): dispatched by the listener as
 * `admission:release-locks` (`SystemOnly`).
 */
final class ReleaseLocksOfRevokedAdmission implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @return int how many locks were removed
     */
    public function handle(string $admissionId, string $revocationReasonCode): int
    {
        // Most revoked tickets were never locked: one plain read answers them.
        // Safe before any lock — the revocation already waited for the
        // admission row, so a `LockAdmission` that held it has committed, and
        // one that comes later finds the ticket revoked and is refused.
        if (! AdmissionLock::withoutBrandScope()->where('admission_id', $admissionId)->exists()) {
            return 0;
        }

        return DB::transaction(function () use ($admissionId, $revocationReasonCode): int {
            // The admission row before the lock rows, the order every lock
            // path takes (`Support\AdmissionLocks`, #596). Inside a
            // revocation's own transaction the row is already held, and
            // this costs nothing.
            /** @var Admission|null $admission */
            $admission = Admission::withoutBrandScope()->whereKey($admissionId)->lockForUpdate()->first();

            if ($admission === null) {
                return 0;
            }

            $locks = AdmissionLock::withoutBrandScope()
                ->where('admission_id', $admissionId)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($locks->isEmpty()) {
                return 0;
            }

            AdmissionLock::withoutBrandScope()->whereKey($locks->modelKeys())->delete();

            foreach ($locks as $lock) {
                AfterCommit::dispatch(new AdmissionUnlocked(
                    lockId: $lock->id,
                    admissionId: $admission->id,
                    eventId: $admission->event_id,
                    brandId: $admission->brand_id,
                    holderUserId: $admission->holder_user_id,
                    originModule: $lock->origin_module,
                    lockReason: $lock->reason,
                    referenceId: $lock->reference_id,
                    reason: AdmissionUnlockReason::Revoked->value,
                    revocationReasonCode: $revocationReasonCode,
                    unlockedAt: now()->toIso8601String(),
                ));
            }

            return $locks->count();
        });
    }
}
