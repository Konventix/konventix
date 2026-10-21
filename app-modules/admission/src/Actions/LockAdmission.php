<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use Illuminate\Support\Facades\DB;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\AdmissionUnlockReason;
use Konventix\Admission\Events\AdmissionLocked;
use Konventix\Admission\Events\AdmissionUnlocked;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\SystemOnly;

/**
 * Writes a ticket lock another module asked for (D-ADM-08, ADR-0085),
 * reached from Platform's `AdmissionLockRequested` through
 * `Listeners\LockAdmissionOnLockRequested`.
 *
 * **The admission row is locked `FOR UPDATE` first**, the same row lock
 * `AssignHolder`, `UnassignHolder` and `ClaimAdmission` take before they
 * ask `Support\AdmissionLocks`, so a lock and a holder change on one ticket
 * serialise: whichever commits first wins, and the other sees its result.
 *
 * Lockable is exactly what `Audience\AdmissionTicketHolding` counts as a
 * valid ticket (D-CMP-40): of the brand and event the request names, held
 * by the person it names, `issued` or `assigned`. Anything else — unknown,
 * revoked, expired, handed on in the meantime — writes nothing and answers
 * `AdmissionUnlocked` with reason `refused`, which the origin treats as a
 * lost ticket. Nothing throws: the request arrives after the origin's
 * commit, and an exception there could only become a 500, never a
 * rollback.
 *
 * Idempotent per (admission, origin, reference): a repeat refreshes `reason`
 * and `label` and emits nothing. The brand comes off the admission row,
 * never ambient context — the request may be raised on the admin host.
 *
 * ADR-0015 step 2 (R7): dispatched by the listener as `admission:lock`;
 * nobody may run it as an operation of their own (`SystemOnly`).
 */
final class LockAdmission implements AuthorizesRows, AuthorizingAction
{
    use SystemOnly;

    public const int LABEL_LENGTH = 160;

    public function handle(
        string $admissionId,
        string $brandId,
        string $eventId,
        string $holderUserId,
        string $originModule,
        string $reason,
        string $referenceId,
        string $label,
    ): ?AdmissionLock {
        $label = self::cleanLabel($label, $originModule);

        return DB::transaction(function () use ($admissionId, $brandId, $eventId, $holderUserId, $originModule, $reason, $referenceId, $label): ?AdmissionLock {
            /** @var Admission|null $admission */
            $admission = Admission::withoutBrandScope()
                ->whereKey($admissionId)
                ->lockForUpdate()
                ->first();

            if ($admission === null || ! $this->lockable($admission, $brandId, $eventId, $holderUserId)) {
                AfterCommit::dispatch(new AdmissionUnlocked(
                    lockId: null,
                    admissionId: $admissionId,
                    eventId: $eventId,
                    brandId: $brandId,
                    holderUserId: $admission?->holder_user_id,
                    originModule: $originModule,
                    lockReason: $reason,
                    referenceId: $referenceId,
                    reason: AdmissionUnlockReason::Refused->value,
                    revocationReasonCode: null,
                    unlockedAt: now()->toIso8601String(),
                ));

                return null;
            }

            /** @var AdmissionLock|null $existing */
            $existing = AdmissionLock::withoutBrandScope()
                ->where('brand_id', $admission->brand_id)
                ->where('admission_id', $admission->id)
                ->where('origin_module', $originModule)
                ->where('reference_id', $referenceId)
                ->first();

            if ($existing !== null) {
                $existing->forceFill(['reason' => $reason, 'label' => $label])->save();

                return $existing;
            }

            $lock = new AdmissionLock([
                'admission_id' => $admission->id,
                'origin_module' => $originModule,
                'reason' => $reason,
                'reference_id' => $referenceId,
                'label' => $label,
            ]);
            // brand_id off the admission row, not ambient context (ADR-0010).
            $lock->forceFill(['brand_id' => $admission->brand_id])->save();

            AfterCommit::dispatch(new AdmissionLocked(
                lockId: $lock->id,
                admissionId: $admission->id,
                eventId: $admission->event_id,
                brandId: $admission->brand_id,
                holderUserId: $holderUserId,
                originModule: $originModule,
                reason: $reason,
                referenceId: $referenceId,
                lockedAt: now()->toIso8601String(),
            ));

            return $lock;
        });
    }

    private function lockable(Admission $admission, string $brandId, string $eventId, string $holderUserId): bool
    {
        return $admission->brand_id === $brandId
            && $admission->event_id === $eventId
            && $admission->holder_user_id === $holderUserId
            && in_array($admission->state, [AdmissionState::Issued, AdmissionState::Assigned], true);
    }

    /**
     * The origin's wording, trimmed to the column; an empty one falls back
     * to the module's name so a refusal still says something.
     */
    private static function cleanLabel(string $label, string $originModule): string
    {
        $label = trim($label);

        return mb_substr($label === '' ? $originModule : $label, 0, self::LABEL_LENGTH);
    }
}
