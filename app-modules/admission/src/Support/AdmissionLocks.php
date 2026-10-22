<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 *
 * **Lock order** (ADR-0085, #596), the same on every path that writes
 * `admission_locks`: first the reference's advisory lock
 * (`serialiseReference()`, only on the paths that address a reference —
 * `LockAdmission`, `ReleaseAdmissionLocks`), then the admission row(s)
 * `FOR UPDATE` in ULID order, then the lock rows. A path that already holds
 * an admission row never waits on a reference lock afterwards, so no two
 * paths can wait on each other in a cycle.
 */
final class AdmissionLocks
{
    /** The columns `origin_module` and `reason` are this long. */
    public const int KEY_LENGTH = 64;

    /**
     * Whether a request's keys fit what `admission_locks` can hold: an
     * origin module and a reason of 1 to 64 characters, and a ULID
     * reference. Anything else is refused at the Action's door rather than
     * thrown by the database inside a synchronous listener (#596).
     */
    public static function acceptsKeys(string $originModule, string $reason, string $referenceId): bool
    {
        return self::fitsKey($reason) && self::namesReference($originModule, $referenceId);
    }

    /**
     * Whether an origin module and reference could name a lock at all; a
     * release naming one that cannot has nothing to release.
     */
    public static function namesReference(string $originModule, string $referenceId): bool
    {
        return self::fitsKey($originModule) && Str::isUlid($referenceId);
    }

    /**
     * The reference's transaction-scoped advisory lock: a lock and a release
     * of one (brand, origin, reference) never run side by side. A row lock
     * cannot do this alone — a release looking for the lock rows of a
     * reference cannot lock a row an uncommitted `LockAdmission` has not
     * made visible yet, and would release nothing while that lock lands a
     * moment later, orphaned (#596). Call inside the transaction, first.
     */
    public static function serialiseReference(string $brandId, string $originModule, string $referenceId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            implode('|', ['admission-lock', $brandId, $originModule, $referenceId]),
        ]);
    }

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

    private static function fitsKey(string $key): bool
    {
        return $key !== '' && trim($key) === $key && mb_strlen($key) <= self::KEY_LENGTH;
    }
}
