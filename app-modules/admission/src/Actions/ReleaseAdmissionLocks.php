<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionUnlockReason;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Admission\Support\AdmissionLocks;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Removes the locks an origin module gives up (D-ADM-08, ADR-0085), reached
 * from Platform's `AdmissionLockReleased` through
 * `Listeners\ReleaseAdmissionLocksOnLockReleased`.
 *
 * Without an admission id every lock of (origin, reference) on the brand
 * goes — a team entry frees each member's ticket at once; with one, only
 * that admission's. Each removed lock is announced as `AdmissionUnlocked`
 * with reason `released`, after commit. Releasing nothing is a no-op and
 * says nothing, so a replayed release is harmless.
 *
 * **Lock order** (`Support\AdmissionLocks`, #596): the reference's advisory
 * lock, then the admission rows in ULID order, then the lock rows — the
 * order `LockAdmission` takes. Locking only the lock rows, as the first
 * version did, let a release running beside an uncommitted `LockAdmission`
 * find nothing and return, after which the lock landed with nobody left to
 * release it. A reference that cannot name a lock (an origin over 64
 * characters, a reference that is no ULID) releases nothing.
 *
 * ADR-0015 step 2 (R7): dispatched by the listener as `admission:unlock`, and
 * by `admission:release-locks`, the operator's repair for a lock its origin
 * never gave up (`SystemOnly`).
 *
 * @see ReleaseLocksOfRevokedAdmission — the other way a lock ends.
 */
final class ReleaseAdmissionLocks implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    /**
     * @return int how many locks were removed
     */
    public function handle(string $brandId, string $originModule, string $referenceId, ?string $admissionId = null): int
    {
        if (! AdmissionLocks::namesReference($originModule, $referenceId)) {
            return 0;
        }

        return DB::transaction(function () use ($brandId, $originModule, $referenceId, $admissionId): int {
            // The reference first: a `LockAdmission` of it still in flight
            // commits before this goes on, so its row is seen (#596).
            AdmissionLocks::serialiseReference($brandId, $originModule, $referenceId);

            $ofReference = static fn () => AdmissionLock::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('origin_module', $originModule)
                ->where('reference_id', $referenceId)
                ->when($admissionId !== null, fn ($query) => $query->where('admission_id', $admissionId));

            /** @var list<string> $admissionIds */
            $admissionIds = $ofReference()->distinct()->orderBy('admission_id')->pluck('admission_id')->all();

            if ($admissionIds === []) {
                return 0;
            }

            // Then the admission rows in ULID order — the row lock every
            // holder change and `LockAdmission` take — then the lock rows,
            // read again under it: a revocation that held an admission
            // before us may have removed some already.
            $admissions = Admission::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->whereIn('id', $admissionIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $locks = $ofReference()->orderBy('id')->lockForUpdate()->get();

            if ($locks->isEmpty()) {
                return 0;
            }

            AdmissionLock::withoutBrandScope()->whereKey($locks->modelKeys())->delete();

            foreach ($locks as $lock) {
                /** @var Admission $admission */
                $admission = $admissions->get($lock->admission_id);

                AfterCommit::dispatch(new AdmissionUnlocked(
                    lockId: $lock->id,
                    admissionId: $lock->admission_id,
                    eventId: $admission->event_id,
                    brandId: $lock->brand_id,
                    holderUserId: $admission->holder_user_id,
                    originModule: $lock->origin_module,
                    lockReason: $lock->reason,
                    referenceId: $lock->reference_id,
                    reason: AdmissionUnlockReason::Released->value,
                    revocationReasonCode: null,
                    unlockedAt: now()->toIso8601String(),
                ));
            }

            return $locks->count();
        });
    }
}
