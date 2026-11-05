<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Events\AdmissionRevoked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EntranceDeltaEntry;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Revokes the crew ticket of a person who is no longer crew of an event (#130,
 * #661) — the reverse of {@see IssueCrewAdmission}.
 *
 * Unlike {@see RevokeAdmissionsForRegistration}, a ticket that already has an
 * accepted check-in is revoked all the same: somebody who is not crew keeps no
 * door access, and the `revoked` delta entry carries that to the devices.
 *
 * Revokes **every** live crew ticket of the person and event, not one: before
 * #661 a person could hold one per shift, and the answer to "they are not crew
 * any more" is the same for all of them. Idempotent: a second call, or a call
 * for a person who never had a ticket, returns an empty list and emits nothing.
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

    public const string REASON_CREW_REMOVED = 'crew_removed';

    /**
     * @return list<Admission> the tickets this call revoked
     */
    public function handle(string $eventId, string $brandId, string $userId, string $reason = self::REASON_CREW_REMOVED): array
    {
        return DB::transaction(function () use ($eventId, $brandId, $userId, $reason): array {
            CollapseCrewAdmissions::lockPerson($brandId, $eventId, $userId);

            $revoked = [];

            $live = Admission::withoutBrandScope()
                ->crew()
                ->where('brand_id', $brandId)
                ->where('event_id', $eventId)
                ->where('holder_user_id', $userId)
                ->where('state', '<>', AdmissionState::Revoked->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($live as $admission) {
                $admission->forceFill(['state' => AdmissionState::Revoked])->save();

                $entry = new EntranceDeltaEntry([
                    'event_id' => $admission->event_id,
                    'admission_id' => $admission->id,
                    'kind' => EntranceDeltaEntry::KIND_REVOKED,
                ]);
                // brand_id from the admission, not ambient context (ADR-0010).
                $entry->forceFill(['brand_id' => $admission->brand_id])->save();

                AfterCommit::dispatch(new AdmissionRevoked(
                    admissionId: $admission->id,
                    registrationId: null,
                    eventId: $admission->event_id,
                    brandId: $admission->brand_id,
                    revokedByUserId: null,
                    reasonCode: $reason,
                    revokedAt: now()->toIso8601String(),
                ));

                $revoked[] = $admission;
            }

            return $revoked;
        });
    }
}
