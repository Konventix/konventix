<?php

declare(strict_types=1);

namespace Konventix\Admission\Audience;

use Illuminate\Support\LazyCollection;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Messaging\Contracts\AdmittedAudience;

/**
 * Answers Messaging's `AdmittedAudience` from `admissions` (#102): every
 * account that holds an assigned admission for the event on that brand,
 * each once. `Assigned` is the only state that carries a holder —
 * `ClaimAdmission`, `AssignHolder` and `IssueCrewAdmission` write both
 * together, `UnassignHolder` clears the holder — so crew admissions count,
 * while a revoked or expired admission (which keeps its holder) does not.
 * An unclaimed ticket's buyer is reached through `registered`, not here.
 * Check-in state stays out of it. Stateless.
 *
 * It escapes `BrandScope` and filters with `forBrand()` on the brand it is
 * asked about: the caller is a queued listener with no request behind it,
 * and may run on the operator admin host, where the scope reads an empty
 * table (`.ai/rules/app-modules-src.md`). Account state and membership are
 * Identity's narrowing, not this answer's.
 */
final class AdmissionHolderAudience implements AdmittedAudience
{
    /**
     * @return LazyCollection<int, string>
     */
    public function admittedIdsOf(string $brandId, string $eventId): LazyCollection
    {
        return Admission::withoutBrandScope()
            ->forBrand($brandId)
            ->where('event_id', $eventId)
            ->where('state', AdmissionState::Assigned)
            ->whereNotNull('holder_user_id')
            ->select('holder_user_id')
            ->distinct()
            ->orderBy('holder_user_id')
            ->toBase()
            ->cursor()
            ->map(static fn (object $row): string => (string) $row->holder_user_id);
    }
}
