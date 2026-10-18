<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Revokes the crew badge behind a released shift assignment (#130, #134) —
 * the reverse of {@see IssueCrewAdmission}.
 *
 * Unlike {@see RevokeAdmissionsForRegistration}, an admission that already
 * has an accepted check-in is revoked all the same: a released helper keeps
 * no door access, and the `revoked` delta entry carries that to the devices.
 *
 * Idempotent on `assignment_id`: a second release (or a release for an
 * assignment that never issued a badge) returns null and emits nothing.
 * `AdmissionRevoked` is dispatched after commit, so no listener sees a
 * revocation that later rolls back.
 *
 * Takes scalars, never Staffing's classes — the thin listener unpacks the
 * event (ADR-0004).
 *
 * ADR-0015 step 2 (R7): reached only from inside another Action (`->handle()`) or
 * dispatched by a listener or command as its named system actor; nobody may
 * run it as an operation of their own (`SystemOnly`).
 */
final class RevokeCrewAdmission implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const string REASON_ASSIGNMENT_RELEASED = 'assignment_released';

    public function handle(string $assignmentId, string $brandId, string $reason = self::REASON_ASSIGNMENT_RELEASED): ?Admission
    {
        return DB::transaction(function () use ($assignmentId, $brandId, $reason): ?Admission {
            $admission = Admission::withoutBrandScope()
                ->where('brand_id', $brandId)
                ->where('assignment_id', $assignmentId)
                ->lockForUpdate()
                ->first();

            if ($admission === null || $admission->state === AdmissionState::Revoked) {
                return null;
            }

            $admission->forceFill(['state' => AdmissionState::Revoked])->save();

            $entry = new EntranceDeltaEntry([
                'event_id' => $admission->event_id,
                'admission_id' => $admission->id,
                'kind' => EntranceDeltaEntry::KIND_REVOKED,
            ]);
            // brand_id from the admission, not ambient context (ADR-0010).
            $entry->forceFill(['brand_id' => $admission->brand_id])->save();

            DB::afterCommit(static fn () => event(new AdmissionRevoked(
                admissionId: $admission->id,
                registrationId: null,
                eventId: $admission->event_id,
                brandId: $admission->brand_id,
                revokedByUserId: null,
                reasonCode: $reason,
                revokedAt: now()->toIso8601String(),
            )));

            return $admission;
        });
    }
}
