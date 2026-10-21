<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Data\AdmissionLockData;
use Konventix\Admission\Exceptions\AdmissionLockedException;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\AdmissionLock;

/**
 * Reading `admission_locks` (D-ADM-08, ADR-0085): the guard every holder
 * change runs, and the rows the ticket manager and the console show.
 *
 * The guard belongs **inside** the caller's transaction, after the admission
 * row is locked `FOR UPDATE`: `Actions\LockAdmission` takes the same row lock
 * before it writes, so a lock and a holder change on one ticket serialise
 * and neither can slip past the other.
 *
 * Every read escapes `BrandScope` and names the admission's own brand or id:
 * the callers run on the admin host and from listeners
 * (`.ai/rules/app-modules-src.md`).
 */
final class AdmissionLocks
{
    /**
     * Throws when anything holds this admission, naming every holder of it,
     * oldest first.
     *
     * @throws AdmissionLockedException
     */
    public static function refuseHolderChange(Admission $admission): void
    {
        /** @var list<string> $labels */
        $labels = AdmissionLock::withoutBrandScope()
            ->where('brand_id', $admission->brand_id)
            ->where('admission_id', $admission->id)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('label')
            ->all();

        if ($labels !== []) {
            throw AdmissionLockedException::holderChange($labels);
        }
    }

    /**
     * The locks of these admissions, oldest first, keyed by admission id —
     * one query for a whole ticket manager. An admission without a lock has
     * no key.
     *
     * @param  list<string>  $admissionIds
     * @return array<string, list<AdmissionLockData>>
     */
    public static function dataFor(string $brandId, array $admissionIds): array
    {
        if ($admissionIds === []) {
            return [];
        }

        $locks = AdmissionLock::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereIn('admission_id', $admissionIds)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        $byAdmission = [];

        foreach ($locks as $lock) {
            $byAdmission[$lock->admission_id][] = new AdmissionLockData(
                originModule: $lock->origin_module,
                reason: $lock->reason,
                label: $lock->label,
                lockedAt: $lock->created_at?->toIso8601String(),
            );
        }

        return $byAdmission;
    }
}
